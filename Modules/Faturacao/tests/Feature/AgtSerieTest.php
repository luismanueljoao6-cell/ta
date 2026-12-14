<?php

namespace Modules\Faturacao\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Models\Empresa;
use Modules\Core\Services\TenantManager;
use Modules\Faturacao\Exceptions\AgtException;
use Modules\Faturacao\Models\Serie;
use Modules\Faturacao\Services\AgtClient;
use Modules\Faturacao\Services\AgtSerieService;
use Modules\Faturacao\Services\NumeracaoService;
use Modules\Faturacao\Support\Jws;
use Tests\TestCase;

class AgtSerieTest extends TestCase
{
    use RefreshDatabase;

    protected string $publicaEmpresa;

    protected string $publicaSoftware;

    protected string $ultimoAutorizado = '1000';

    protected bool $agtSimulada = false;

    protected function setUp(): void
    {
        parent::setUp();

        [$privadaEmpresa, $this->publicaEmpresa] = $this->gerarPar();
        [$privadaSoftware, $this->publicaSoftware] = $this->gerarPar();

        config([
            'faturacao.chave_privada_path' => $privadaEmpresa,
            'faturacao.chaves_dir' => $this->instalarChaveDaEmpresa($privadaEmpresa),
            'faturacao.agt.software.chave_privada_path' => $privadaSoftware,
            'faturacao.agt.software.product_id' => 'Saas1 Teste',
            'faturacao.agt.software.product_version' => '1.0.0',
            'faturacao.agt.software.signature_version' => 1,
            'faturacao.agt.utilizador' => 'produtor',
            'faturacao.agt.palavra_passe' => 's3nh@',
            'faturacao.agt.ambiente' => 'homologacao',
            'faturacao.saft_software_validation_number' => 'C_134',
        ]);
    }

    /** Cria {chaves_dir}/{NIF}.pem — com a AGT ativa a chave genérica já não é aceite. */
    protected function instalarChaveDaEmpresa(string $privadaEmpresa, string $nif = '5001636863'): string
    {
        $dir = sys_get_temp_dir().'/agt-chaves-'.uniqid();
        mkdir($dir);
        copy($privadaEmpresa, "{$dir}/{$nif}.pem");

        $this->beforeApplicationDestroyed(function () use ($dir, $nif) {
            @unlink("{$dir}/{$nif}.pem");
            @rmdir($dir);
        });

        return $dir;
    }

    /** @return array{0: string, 1: string} caminhos [privada, publica] */
    protected function gerarPar(): array
    {
        $recurso = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($recurso, $privadaPem);

        $privada = sys_get_temp_dir().'/agt-priv-'.uniqid().'.pem';
        $publica = sys_get_temp_dir().'/agt-pub-'.uniqid().'.pem';
        file_put_contents($privada, $privadaPem);
        file_put_contents($publica, openssl_pkey_get_details($recurso)['key']);

        $this->beforeApplicationDestroyed(function () use ($privada, $publica) {
            @unlink($privada);
            @unlink($publica);
        });

        return [$privada, $publica];
    }

    protected function empresa(): Empresa
    {
        return Empresa::create(['nome_comercial' => 'Loja AGT', 'nif' => '5001636863']);
    }

    protected function marcarSerieReconciliada(Serie $serie, string $estado = 'U', string $metodo = 'FESF'): void
    {
        $serie->update([
            'estado_agt' => $estado,
            'metodo_faturacao_agt' => $metodo,
            'agt_sincronizada_em' => now(),
        ]);
    }

    protected function respostaSerie(string $ultimo = '1000'): void
    {
        $this->ultimoAutorizado = $ultimo;

        if ($this->agtSimulada) {
            return;
        }

        $this->agtSimulada = true;

        // Um só Http::fake(): chamadas seguintes não substituem as respostas anteriores
        // (ganha a primeira que corresponder), por isso a resposta lê a propriedade.
        Http::fake(['*' => fn () => Http::response([
            'resultCode' => 1,
            'errorList' => [''],
            'seriesFEResult' => [
                'seriesCode' => 'FT6325S2C',
                'authorizedQuantity' => $this->ultimoAutorizado,
                'firstDocumentNo' => '1',
                'lastDocumentNo' => $this->ultimoAutorizado,
            ],
        ], 200)]);
    }

    public function test_solicitar_serie_envia_pedido_assinado_e_guarda_o_intervalo_autorizado(): void
    {
        $this->respostaSerie();
        $serie = app(AgtSerieService::class)->solicitar($this->empresa(), 'FT', 2026);

        $this->assertSame('FT6325S2C', $serie->agt_codigo);
        $this->assertSame('SEDE', $serie->estabelecimento);
        $this->assertSame(0, $serie->ultimo_numero);
        $this->assertSame(1000, $serie->ultimo_numero_autorizado);

        [$pedido] = Http::recorded()[0];
        $dados = $pedido->data();

        $this->assertSame('https://sifphml.minfin.gov.ao/sigt/fe/v1/solicitarSerie', $pedido->url());
        $this->assertSame('Basic '.base64_encode('produtor:s3nh@'), $pedido->header('Authorization')[0]);
        $this->assertSame('2.0', $dados['schemaVersion']);
        $this->assertSame('5001636863', $dados['taxRegistrationNumber']);
        $this->assertSame('FT', $dados['documentType']);
        $this->assertSame('N', $dados['seriesContingencyIndicator']);

        // jwsSignature (chave do emissor): objecto exacto indicado pela AGT.
        $this->assertSame(
            '{"taxRegistrationNumber":"5001636863","seriesYear":2026,"documentType":"FT","establishmentNumber":"SEDE","seriesContingencyIndicator":"N"}',
            Jws::payload($dados['jwsSignature']),
        );
        $this->assertTrue(Jws::verificar($dados['jwsSignature'], openssl_pkey_get_public((string) file_get_contents($this->publicaEmpresa))));

        // jwsSoftwareSignature (chave do software): softwareInfoDetail inteiro.
        $assinaturaSoftware = $dados['softwareInfo']['jwsSoftwareSignature'];
        $this->assertSame('{"productId":"Saas1 Teste","productVersion":"1.0.0","softwareValidationNumber":"C_134"}', Jws::payload($assinaturaSoftware));
        $this->assertTrue(Jws::verificar($assinaturaSoftware, openssl_pkey_get_public((string) file_get_contents($this->publicaSoftware))));
    }

    public function test_numeracao_com_serie_agt_usa_o_codigo_da_serie_e_respeita_o_limite(): void
    {
        config(['faturacao.agt.ativo' => true]);
        $empresa = $this->empresa();
        $this->respostaSerie('2');
        $serie = app(AgtSerieService::class)->solicitar($empresa, 'FT', now()->year);
        $this->marcarSerieReconciliada($serie);

        $numeracao = app(NumeracaoService::class);

        $this->assertSame('FT FT6325S2C/1', $numeracao->proximoNumero($empresa->id, 'FT')['numero_documento']);
        $this->assertSame('FT FT6325S2C/2', $numeracao->proximoNumero($empresa->id, 'FT')['numero_documento']);

        $this->expectException(AgtException::class);
        $this->expectExceptionMessage('esgotou');

        $numeracao->proximoNumero($empresa->id, 'FT');
    }

    public function test_extensao_de_serie_aumenta_o_limite_sem_reiniciar_a_numeracao(): void
    {
        config(['faturacao.agt.ativo' => true]);
        $empresa = $this->empresa();
        $this->respostaSerie('1');
        $serie = app(AgtSerieService::class)->solicitar($empresa, 'FT', now()->year);
        $this->marcarSerieReconciliada($serie);
        app(NumeracaoService::class)->proximoNumero($empresa->id, 'FT');

        $this->respostaSerie('5');
        $serie = app(AgtSerieService::class)->solicitar($empresa, 'FT', now()->year);

        $this->assertSame(1, $serie->ultimo_numero);
        $this->assertSame(5, $serie->ultimo_numero_autorizado);
        $this->assertSame('FT FT6325S2C/2', app(NumeracaoService::class)->proximoNumero($empresa->id, 'FT')['numero_documento']);
    }

    public function test_migracao_repara_indice_unico_sem_perder_historico_existente(): void
    {
        // A migração contém DDL, que no MySQL pode confirmar implicitamente
        // a transacção aberta pelo RefreshDatabase. Executá-la numa ligação
        // SQLite isolada evita contaminar os testes MySQL da suite.
        config([
            'database.connections.agt_migration_test' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
                'busy_timeout' => null,
                'journal_mode' => null,
                'synchronous' => null,
                'transaction_mode' => 'DEFERRED',
            ],
        ]);

        $ligacaoAnterior = DB::getDefaultConnection();

        try {
            DB::setDefaultConnection('agt_migration_test');
            DB::purge('agt_migration_test');

            Schema::create('empresas', function (Blueprint $table): void {
                $table->id();
            });

            Schema::create('series', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
                $table->timestamp('agt_criada_em')->nullable();
            });

            Schema::create('agt_series_reconciliacoes', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
                $table->foreignId('serie_id')->constrained('series')->cascadeOnDelete();
                $table->string('estado_agt', 1);
                $table->string('metodo_faturacao_agt', 4);
                $table->char('resposta_hash', 64);
                $table->json('dados_resposta');
                $table->timestamp('consultado_em', 6);
                $table->timestamps();
                $table->index(
                    ['empresa_id', 'serie_id', 'consultado_em'],
                    'agt_series_reconciliacoes_consulta_idx',
                );
                // Simula a estrutura existente cujo índice único falta.
            });

            $empresaId = DB::table('empresas')->insertGetId([]);
            $serieId = DB::table('series')->insertGetId([
                'empresa_id' => $empresaId,
            ]);
            $hash = str_repeat('a', 64);

            DB::table('agt_series_reconciliacoes')->insert([
                'empresa_id' => $empresaId,
                'serie_id' => $serieId,
                'estado_agt' => 'U',
                'metodo_faturacao_agt' => 'FESF',
                'resposta_hash' => $hash,
                'dados_resposta' => json_encode(['seriesCode' => 'FT6325S2C'], JSON_THROW_ON_ERROR),
                'consultado_em' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $migracao = require base_path('Modules/Faturacao/database/migrations/2026_12_13_000001_add_reconciliacao_agt_to_series_table.php');
            $migracao->up();

            $this->assertSame(1, DB::table('agt_series_reconciliacoes')->count());
            $this->assertDatabaseHas('agt_series_reconciliacoes', [
                'serie_id' => $serieId,
                'resposta_hash' => $hash,
            ]);
            $this->assertTrue(Schema::hasIndex('agt_series_reconciliacoes', 'agt_series_reconciliacoes_snapshot_uq'));
            $this->assertTrue(Schema::hasIndex('agt_series_reconciliacoes', 'agt_series_reconciliacoes_consulta_idx'));
        } finally {
            DB::disconnect('agt_migration_test');
            DB::setDefaultConnection($ligacaoAnterior);
            DB::purge('agt_migration_test');
        }
    }

    public function test_listar_series_assina_apenas_nif_e_actualiza_apenas_serie_local_correspondente(): void
    {
        $empresa = $this->empresa();
        $serie = Serie::create([
            'empresa_id' => $empresa->id,
            'tipo_documento' => 'FT',
            'ano' => 2026,
            'prefixo' => 'FT6325S2C',
            'ultimo_numero' => 7,
            'agt_codigo' => 'FT6325S2C',
            'estabelecimento' => 'SEDE',
            'contingencia' => 'N',
            'quantidade_autorizada' => 100,
            'ultimo_numero_autorizado' => 80,
        ]);

        Http::fake(['*listarSeries' => Http::response([
            'resultCode' => 1,
            'seriesResultCount' => 1,
            'seriesInfo' => [[
                'seriesCode' => 'FT6325S2C',
                'seriesYear' => 2026,
                'documentType' => 'FT',
                'seriesStatus' => 'U',
                'seriesCreationDate' => '2026-01-02',
                'firstDocumentApproved' => '1',
                'lastDocumentApproved' => '100',
                'firstDocumentCreated' => 'FT FT6325S2C/1',
                'lastDocumentCreated' => 'FT FT6325S2C/7',
                'invoicingMethod' => 'FESF',
                'seriesContingencyIndicator' => 'N',
            ]],
        ], 200)]);

        $resultado = app(AgtSerieService::class)->listar($empresa);

        $this->assertSame(['consultadas' => 1, 'reconciliadas' => 1, 'desconhecidas' => 0, 'obsoletas' => 0], $resultado);
        $serie->refresh();
        $this->assertSame('U', $serie->estado_agt);
        $this->assertSame('FESF', $serie->metodo_faturacao_agt);
        $this->assertSame(7, $serie->ultimo_numero, 'A reconciliação nunca reinicia a numeração local.');
        $this->assertSame(100, $serie->ultimo_numero_autorizado, 'O limite passa a reflectir o último documento oficialmente aprovado.');
        $this->assertDatabaseHas('agt_series_reconciliacoes', [
            'empresa_id' => $empresa->id,
            'serie_id' => $serie->id,
            'estado_agt' => 'U',
            'metodo_faturacao_agt' => 'FESF',
        ]);

        // Repetir a mesma resposta actualiza o snapshot, sem duplicar o histórico.
        app(AgtSerieService::class)->listar($empresa);
        $this->assertDatabaseCount('agt_series_reconciliacoes', 1);

        [$pedido] = Http::recorded()[0];
        $dados = $pedido->data();
        $this->assertSame('https://sifphml.minfin.gov.ao/sigt/fe/v1/listarSeries', $pedido->url());
        $this->assertSame('SEDE', $dados['establishmentNumber']);
        $this->assertSame(
            '{"taxRegistrationNumber":"5001636863"}',
            Jws::payload($dados['jwsSignature']),
        );
    }

    public function test_reconciliacao_avanca_ate_ao_primeiro_numero_aprovado_sem_recuar(): void
    {
        config(['faturacao.agt.ativo' => true]);
        $empresa = $this->empresa();
        $serie = Serie::create([
            'empresa_id' => $empresa->id,
            'tipo_documento' => 'FT',
            'ano' => now()->year,
            'prefixo' => 'FT6325S2C',
            'ultimo_numero' => 7,
            'agt_codigo' => 'FT6325S2C',
            'estabelecimento' => 'SEDE',
            'contingencia' => 'N',
            'quantidade_autorizada' => 100,
            'ultimo_numero_autorizado' => 100,
        ]);

        Http::fake(['*listarSeries' => Http::response([
            'resultCode' => 1,
            'seriesResultCount' => 1,
            'seriesInfo' => [[
                'seriesCode' => 'FT6325S2C',
                'seriesYear' => now()->year,
                'documentType' => 'FT',
                'seriesStatus' => 'U',
                'seriesCreationDate' => '2026-01-02',
                'firstDocumentApproved' => '50',
                'lastDocumentApproved' => '100',
                'invoicingMethod' => 'FESF',
                'seriesContingencyIndicator' => 'N',
            ]],
        ], 200)]);

        app(AgtSerieService::class)->listar($empresa);

        $this->assertSame(49, $serie->fresh()->ultimo_numero);
        $this->assertSame(
            'FT FT6325S2C/50',
            app(NumeracaoService::class)->proximoNumero($empresa->id, 'FT')['numero_documento'],
        );
    }

    public function test_listar_series_aceita_resultado_vazio_formal(): void
    {
        Http::fake(['*listarSeries' => Http::response([
            'resultCode' => 1,
            'seriesResultCount' => 0,
            'seriesInfo' => [],
        ], 200)]);

        $resultado = app(AgtSerieService::class)->listar($this->empresa());

        $this->assertSame(['consultadas' => 0, 'reconciliadas' => 0, 'desconhecidas' => 0, 'obsoletas' => 0], $resultado);
    }

    public function test_listar_series_nao_cria_automaticamente_codigos_desconhecidos(): void
    {
        Http::fake(['*listarSeries' => Http::response([
            'resultCode' => 1,
            'seriesResultCount' => 1,
            'seriesInfo' => [[
                'seriesCode' => 'FT-NAO-LOCAL',
                'seriesYear' => 2026,
                'documentType' => 'FT',
                'seriesStatus' => 'A',
                'seriesCreationDate' => '2026-01-02',
                'firstDocumentApproved' => '1',
                'lastDocumentApproved' => '100',
                'invoicingMethod' => 'FESF',
                'seriesContingencyIndicator' => 'N',
            ]],
        ], 200)]);

        $empresa = $this->empresa();
        $resultado = app(AgtSerieService::class)->listar($empresa);

        $this->assertSame(['consultadas' => 1, 'reconciliadas' => 0, 'desconhecidas' => 1, 'obsoletas' => 0], $resultado);
        $this->assertDatabaseMissing('series', ['empresa_id' => $empresa->id, 'agt_codigo' => 'FT-NAO-LOCAL']);
    }

    public function test_resposta_mais_antiga_nao_substitui_reconciliacao_mais_recente(): void
    {
        $empresa = $this->empresa();
        $serie = Serie::create([
            'empresa_id' => $empresa->id,
            'tipo_documento' => 'FT',
            'ano' => 2026,
            'prefixo' => 'FT6325S2C',
            'ultimo_numero' => 7,
            'agt_codigo' => 'FT6325S2C',
            'estabelecimento' => 'SEDE',
            'contingencia' => 'N',
            'quantidade_autorizada' => 100,
            'ultimo_numero_autorizado' => 100,
            'estado_agt' => 'U',
            'metodo_faturacao_agt' => 'FESF',
            'agt_sincronizada_em' => now()->addMinute(),
        ]);

        Http::fake(['*listarSeries' => Http::response([
            'resultCode' => 1,
            'seriesResultCount' => 1,
            'seriesInfo' => [[
                'seriesCode' => 'FT6325S2C',
                'seriesYear' => 2026,
                'documentType' => 'FT',
                'seriesStatus' => 'F',
                'seriesCreationDate' => '2026-01-02',
                'firstDocumentApproved' => '1',
                'lastDocumentApproved' => '100',
                'invoicingMethod' => 'FESF',
                'seriesContingencyIndicator' => 'N',
            ]],
        ], 200)]);

        $resultado = app(AgtSerieService::class)->listar($empresa);

        $this->assertSame(1, $resultado['obsoletas']);
        $this->assertSame('U', $serie->fresh()->estado_agt);
    }

    public function test_listar_series_rejeita_o_typo_serires_info_do_exemplo_nao_formal(): void
    {
        Http::fake(['*listarSeries' => Http::response([
            'resultCode' => 1,
            'seriesResultCount' => 0,
            'seriresInfo' => [],
        ], 200)]);

        $this->expectException(AgtException::class);
        $this->expectExceptionMessage('seriesResultCount e seriesInfo têm de existir');

        app(AgtSerieService::class)->listar($this->empresa());
    }

    public function test_emissao_agt_bloqueia_serie_nao_reconciliada_ou_metodo_incompativel(): void
    {
        config(['faturacao.agt.ativo' => true]);
        $empresa = $this->empresa();
        $serie = Serie::create([
            'empresa_id' => $empresa->id,
            'tipo_documento' => 'FT',
            'ano' => now()->year,
            'prefixo' => 'FT6325S2C',
            'ultimo_numero' => 0,
            'agt_codigo' => 'FT6325S2C',
            'estabelecimento' => 'SEDE',
            'contingencia' => 'N',
            'quantidade_autorizada' => 10,
            'ultimo_numero_autorizado' => 10,
        ]);

        // A associação a um rascunho continua permitida antes da reconciliação.
        $this->assertSame($serie->id, app(NumeracaoService::class)->obterOuCriarSerie($empresa->id, 'FT')->id);

        try {
            app(NumeracaoService::class)->proximoNumero($empresa->id, 'FT');
            $this->fail('A emissão devia exigir reconciliação.');
        } catch (AgtException $e) {
            $this->assertStringContainsString('reconciliada e elegível', $e->getMessage());
        }

        $this->marcarSerieReconciliada($serie, 'U', 'FEPC');
        try {
            app(NumeracaoService::class)->proximoNumero($empresa->id, 'FT');
            $this->fail('A emissão via Portal não pode ser usada pelo software.');
        } catch (AgtException $e) {
            $this->assertStringContainsString('reconciliada e elegível', $e->getMessage());
        }

        $this->marcarSerieReconciliada($serie, 'F', 'FESF');
        try {
            app(NumeracaoService::class)->proximoNumero($empresa->id, 'FT');
            $this->fail('Uma série fechada não pode ser usada na emissão.');
        } catch (AgtException $e) {
            $this->assertStringContainsString('reconciliada e elegível', $e->getMessage());
        }

        $this->marcarSerieReconciliada($serie, 'U', 'FESF');
        $this->assertSame('FT FT6325S2C/1', app(NumeracaoService::class)->proximoNumero($empresa->id, 'FT')['numero_documento']);
    }

    public function test_codigo_agt_reutilizado_com_identidade_diferente_e_rejeitado(): void
    {
        $empresa = $this->empresa();
        $this->respostaSerie('10');

        app(AgtSerieService::class)->solicitar($empresa, 'FT', 2026);

        $this->expectException(AgtException::class);
        $this->expectExceptionMessage('outro tipo, ano, estabelecimento ou regime');

        // A resposta simulada devolve o mesmo seriesCode para um tipo diferente.
        // O serviço não pode transformar silenciosamente a série FT numa série NC.
        app(AgtSerieService::class)->solicitar($empresa, 'NC', 2026);
    }

    public function test_com_agt_ativa_nao_se_inventa_serie_local(): void
    {
        config(['faturacao.agt.ativo' => true]);
        $empresa = $this->empresa();

        $this->expectException(AgtException::class);
        $this->expectExceptionMessage('faturacao:agt-solicitar-serie');

        app(NumeracaoService::class)->obterOuCriarSerie($empresa->id, 'FT');
    }

    public function test_rejeicao_da_agt_devolve_os_codigos_de_erro(): void
    {
        Http::fake(['*' => Http::response(['errorList' => [['idError' => 'E31', 'descriptionError' => 'Código de série já em utilização']]], 400)]);

        try {
            app(AgtSerieService::class)->solicitar($this->empresa(), 'FT', 2026);
        } catch (AgtException $e) {
            $this->assertSame('E31', $e->erros[0]['codigo']);
            $this->assertStringContainsString('E31', $e->getMessage());

            return;
        }

        $this->fail('Era esperada uma AgtException.');
    }

    public function test_sem_credenciais_nada_e_enviado(): void
    {
        Http::fake();
        config(['faturacao.agt.utilizador' => '', 'faturacao.agt.palavra_passe' => '']);

        try {
            app(AgtSerieService::class)->solicitar($this->empresa(), 'FT', 2026);
            $this->fail('Era esperada uma AgtException.');
        } catch (AgtException $e) {
            $this->assertStringContainsString('FATURACAO_AGT_UTILIZADOR', $e->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_producao_exige_numero_de_certificacao_do_software(): void
    {
        Http::fake();
        config(['faturacao.agt.ambiente' => 'producao', 'faturacao.saft_software_validation_number' => '0']);

        $this->expectException(AgtException::class);
        $this->expectExceptionMessage('número de validação do software');

        try {
            app(AgtSerieService::class)->solicitar($this->empresa(), 'FT', 2026);
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_normalizar_erros_aceita_objectos_e_textos_e_ignora_vazios(): void
    {
        $erros = AgtClient::normalizarErros([
            '',
            'falha solta',
            ['idError' => 'E09', 'descriptionError' => 'Factura já consta no repositório'],
        ]);

        $this->assertSame([
            ['codigo' => 'E99', 'descricao' => 'falha solta'],
            ['codigo' => 'E09', 'descricao' => 'Factura já consta no repositório'],
        ], $erros);
    }

    public function test_solicitar_serie_rejeita_empresa_fora_do_tenant_ativo_antes_de_contactar_a_agt(): void
    {
        Http::fake();

        $empresa = $this->empresa();
        $outraEmpresa = Empresa::create(['nome_comercial' => 'Outra Loja AGT', 'nif' => '5001636864']);
        $tenant = app(TenantManager::class);
        $tenant->set((int) $outraEmpresa->id);

        try {
            $this->expectException(\DomainException::class);
            app(AgtSerieService::class)->solicitar($empresa, 'FT', 2026);
        } finally {
            $tenant->clear();
        }

        Http::assertNothingSent();
    }

    public function test_listar_series_rejeita_empresa_fora_do_tenant_ativo_antes_de_contactar_a_agt(): void
    {
        Http::fake();

        $empresa = $this->empresa();
        $outraEmpresa = Empresa::create(['nome_comercial' => 'Outra Loja AGT', 'nif' => '5001636864']);
        $tenant = app(TenantManager::class);
        $tenant->set((int) $outraEmpresa->id);

        try {
            $this->expectException(\DomainException::class);
            app(AgtSerieService::class)->listar($empresa);
        } finally {
            $tenant->clear();
        }

        Http::assertNothingSent();
    }
}
