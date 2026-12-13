<?php

namespace Modules\Faturacao\Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Core\Models\Empresa;
use Modules\Faturacao\Exceptions\AgtException;
use Modules\Faturacao\Models\AgtSubmissao;
use Modules\Faturacao\Models\Cliente;
use Modules\Faturacao\Models\Fatura;
use Modules\Faturacao\Models\Produto;
use Modules\Faturacao\Models\Recibo;
use Modules\Faturacao\Services\AgtDocumentoBuilder;
use Modules\Faturacao\Services\AgtSerieService;
use Modules\Faturacao\Services\AgtSubmissaoService;
use Modules\Faturacao\Services\FaturaService;
use Modules\Faturacao\Services\ReciboService;
use Modules\Faturacao\Support\Jws;
use Modules\Faturacao\Support\NumeroJson;
use Tests\TestCase;

class AgtSubmissaoTest extends TestCase
{
    use RefreshDatabase;

    protected Empresa $empresa;

    protected Cliente $cliente;

    /** @var array<string, mixed> */
    protected array $respostaRegistar = ['requestID' => '202500000010689', 'errorList' => []];

    /** @var array<string, mixed> */
    protected array $respostaEstado = ['resultCode' => '8'];

    protected bool $falharRede = false;

    protected ?int $httpStatusRegistar = null;

    protected bool $falharRedeEstado = false;

    protected int $httpStatusEstado = 200;

    protected function setUp(): void
    {
        parent::setUp();

        // O envio automático é assíncrono; estes testes exercitam o serviço manualmente.
        Queue::fake();

        [$privadaEmpresa] = $this->gerarPar();
        [$privadaSoftware] = $this->gerarPar();

        config([
            'faturacao.chave_privada_path' => $privadaEmpresa,
            'faturacao.chaves_dir' => $this->instalarChaveDaEmpresa($privadaEmpresa),
            'faturacao.agt.ativo' => true,
            'faturacao.agt.rg_alocacao_homologada' => true,
            'faturacao.agt.ambiente' => 'homologacao',
            'faturacao.agt.utilizador' => 'produtor',
            'faturacao.agt.palavra_passe' => 's3nh@',
            'faturacao.agt.software.chave_privada_path' => $privadaSoftware,
            'faturacao.agt.software.signature_version' => 1,
            'faturacao.saft_software_validation_number' => 'C_134',
        ]);

        $this->empresa = Empresa::create(['nome_comercial' => 'Loja AGT', 'nif' => '5001636863']);
        $this->cliente = Cliente::create(['empresa_id' => $this->empresa->id, 'nome' => 'Cliente Teste', 'nif' => null]);

        $this->fingirAgt();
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

    /** @return array{0: string} */
    protected function gerarPar(): array
    {
        $recurso = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($recurso, $privadaPem);

        $privada = sys_get_temp_dir().'/agt-priv-'.uniqid().'.pem';
        file_put_contents($privada, $privadaPem);
        $this->beforeApplicationDestroyed(fn () => @unlink($privada));

        return [$privada];
    }

    /**
     * Simula a AGT uma só vez (um novo Http::fake() apagaria os pedidos
     * gravados e as respostas antigas ganhariam às novas); as respostas lidas
     * aqui vêm das propriedades, que cada teste pode alterar.
     */
    protected function fingirAgt(): void
    {
        Http::fake([
            '*solicitarSerie' => fn (Request $r) => Http::response([
                'resultCode' => 1,
                'errorList' => [''],
                'seriesFEResult' => [
                    'seriesCode' => $r['documentType'].'6325S2C',
                    'authorizedQuantity' => '1000',
                    'firstDocumentNo' => '1',
                    'lastDocumentNo' => '1000',
                ],
            ], 200),
            '*registarFactura' => fn () => $this->falharRede
                ? throw new ConnectionException('timeout')
                : Http::response(
                    $this->respostaRegistar,
                    $this->httpStatusRegistar ?? (isset($this->respostaRegistar['requestID']) ? 200 : 400),
                ),
            '*obterEstado' => fn () => $this->falharRedeEstado
                ? throw new ConnectionException('timeout')
                : Http::response($this->respostaEstado, $this->httpStatusEstado),
        ]);
    }

    protected function solicitarSerieReconciliada(string $tipo): void
    {
        $serie = app(AgtSerieService::class)->solicitar($this->empresa, $tipo, now()->year);

        // Fixture: simula a série já devolvida e confirmada pela listagem oficial da AGT.
        DB::table('series')->where('id', $serie->id)->update([
            'estado_agt' => 'U',
            'metodo_faturacao_agt' => 'FESF',
            'agt_sincronizada_em' => now(),
        ]);
    }

    protected function emitirFatura(): Fatura
    {
        foreach (['FT', 'RC'] as $tipo) {
            app(AgtSerieService::class)->solicitar($this->empresa, $tipo, now()->year);
        }

        // Fixture de testes: representa uma resposta listarSeries da AGT já validada.
        DB::table('series')
            ->where('empresa_id', $this->empresa->id)
            ->update(['estado_agt' => 'U', 'metodo_faturacao_agt' => 'FESF', 'agt_sincronizada_em' => now()]);

        $servico = app(FaturaService::class);
        $produto = Produto::create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'SERV-'.uniqid(),
            'nome' => 'Serviço',
            'unidade' => 'UN',
            'preco_unitario' => '1000.00',
            'taxa_iva' => '14',
            'ativo' => true,
            'controla_stock' => false,
            'saft_product_type' => 'S',
            'saft_product_number_code' => 'SERV-'.uniqid(),
        ]);
        $linhas = [[
            'produto_id' => $produto->id,
            'descricao' => 'Serviço',
            'quantidade' => 1,
            'preco_unitario' => 1000,
            'taxa_iva' => 14,
            'operation_type' => 'SG',
            'tax_point_date' => now()->toDateString(),
        ]];

        return $servico->emitir($servico->criarRascunho($this->empresa, $this->cliente, $linhas));
    }

    protected function pedidoPara(string $servico): Request
    {
        return collect(Http::recorded())->map(fn ($par) => $par[0])->first(fn (Request $r) => str_contains($r->url(), $servico));
    }

    /** @param array<int, array<string, mixed>> $alocacoes */
    protected function valoresDasAlocacoes(array $alocacoes): array
    {
        return array_map(static fn (array $alocacao): array => [
            'lineNo' => $alocacao['lineNo'],
            'sourceDocumentNo' => $alocacao['sourceDocumentNo'],
            'sourceDocumentDate' => $alocacao['sourceDocumentDate'],
            'valor_sem_iva_centimos' => $alocacao['valor_sem_iva_centimos'],
            'valor_iva_centimos' => $alocacao['valor_iva_centimos'],
            'valor_total_centimos' => $alocacao['valor_total_centimos'],
        ], $alocacoes);
    }

    public function test_emitir_com_agt_ativa_cria_submissao_pendente(): void
    {
        $fatura = $this->emitirFatura();

        $submissao = AgtSubmissao::query()->firstOrFail();
        $this->assertSame('pendente', $submissao->estado);
        $this->assertSame('FT FT6325S2C/1', $submissao->documento_no);
        $this->assertSame($fatura->id, $submissao->documento_id);
    }

    public function test_estado_enviado_e_request_id_sao_persistidos_dentro_de_uma_transaccao(): void
    {
        $this->emitirFatura();

        AgtSubmissao::updating(function (AgtSubmissao $submissao): void {
            if ($submissao->estado === AgtSubmissao::ENVIADO) {
                $this->assertGreaterThan(0, DB::transactionLevel());
            }
        });

        $resultado = app(AgtSubmissaoService::class)->enviarPendentes();

        $this->assertSame(1, $resultado['enviados']);
        $this->assertDatabaseHas('agt_submissoes', [
            'estado' => AgtSubmissao::ENVIADO,
            'request_id' => '202500000010689',
        ]);
    }

    public function test_identidade_e_hash_de_todos_os_documentos_do_lote_sao_persistidos_atomicamente(): void
    {
        $this->emitirFatura();
        $this->emitirFatura();

        AgtSubmissao::updating(function (AgtSubmissao $submissao): void {
            $alterados = array_keys($submissao->getDirty());
            if (array_intersect($alterados, ['submission_uuid', 'submission_timestamp', 'submission_payload_hash']) !== []) {
                $this->assertGreaterThan(0, DB::transactionLevel());
            }
        });

        $resultado = app(AgtSubmissaoService::class)->enviarPendentes();

        $this->assertSame(2, $resultado['enviados']);
        $submissoes = AgtSubmissao::query()->orderBy('id')->get();

        $this->assertCount(2, $submissoes);
        $this->assertNotEmpty($submissoes[0]->submission_uuid);
        $this->assertSame($submissoes[0]->submission_uuid, $submissoes[1]->submission_uuid);
        $this->assertSame($submissoes[0]->submission_timestamp->toISOString(), $submissoes[1]->submission_timestamp->toISOString());
        $this->assertSame($submissoes[0]->submission_payload_hash, $submissoes[1]->submission_payload_hash);
        $this->assertSame(AgtSubmissao::ENVIADO, $submissoes[0]->estado);
        $this->assertSame(AgtSubmissao::ENVIADO, $submissoes[1]->estado);
    }

    public function test_enviar_pendentes_monta_o_documento_segundo_a_especificacao(): void
    {
        $fatura = $this->emitirFatura();

        $res = app(AgtSubmissaoService::class)->enviarPendentes();

        $this->assertSame(1, $res['enviados']);
        $submissao = AgtSubmissao::query()->firstOrFail();
        $this->assertSame('enviado', $submissao->estado);
        $this->assertSame('202500000010689', $submissao->request_id);

        $dados = $this->pedidoPara('registarFactura')->data();
        $this->assertSame('2.0', $dados['schemaVersion']);
        $this->assertSame('5001636863', $dados['taxRegistrationNumber']);
        $this->assertSame(1, $dados['numberOfEntries']);
        $this->assertSame('C_134', $dados['softwareInfo']['softwareInfoDetail']['softwareValidationNumber']);
        $this->assertSame(1, $dados['softwareInfo']['softwareInfoDetail']['signatureVersion']);

        $documento = $dados['documents'][0];
        $this->assertSame('FT FT6325S2C/1', $documento['documentNo']);
        $this->assertSame('N', $documento['documentStatus']);
        $this->assertSame($fatura->hash, $documento['jwsDocumentSignature']);
        $this->assertSame('FT', $documento['documentType']);
        $this->assertSame('999999999', $documento['customerTaxID']);
        $this->assertSame('AO', $documento['customerCountry']);
        $this->assertSame(['taxPayable' => 140, 'netTotal' => 1000, 'grossTotal' => 1140], $documento['documentTotals']);

        $linha = $documento['lines'][0];
        $this->assertSame(1, $linha['lineNumber']);
        $this->assertSame('SG', $linha['operationType']);
        $this->assertSame(1, $linha['quantity']);
        $this->assertSame(1000, $linha['unitPriceBase']);
        $this->assertSame(1000, $linha['creditAmount']);
        $this->assertArrayNotHasKey('debitAmount', $linha);
        $this->assertSame(0, $linha['settlementAmount']);
        $this->assertSame(
            ['taxType' => 'IVA', 'taxCountryRegion' => 'AO', 'taxCode' => 'NOR', 'taxPercentage' => 14, 'taxContribution' => 140],
            $linha['taxes'][0],
        );

        // O que se envia é exactamente o objecto que foi assinado.
        $assinado = json_decode(Jws::payload($documento['jwsDocumentSignature']), true);
        $this->assertSame($assinado['documentTotals'], $documento['documentTotals']);
        $this->assertSame($assinado['documentNo'], $documento['documentNo']);
    }

    public function test_recibo_rc_permanece_bloqueado_ate_resolver_divergencia_do_schema_agt(): void
    {
        $fatura = $this->emitirFatura();

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('schema vivo 2.0 da AGT indica lines para RC');

        app(ReciboService::class)->emitir(
            $this->empresa->id,
            $this->cliente->id,
            '500.00',
            'dinheiro',
            $fatura->id,
        );
    }

    public function test_rg_fica_bloqueado_ate_homologacao_da_alocacao(): void
    {
        $fatura = $this->emitirFatura();
        $this->solicitarSerieReconciliada('RG');
        config(['faturacao.agt.rg_alocacao_homologada' => false]);

        try {
            app(ReciboService::class)->emitirRegularizacao(
                $this->empresa->id,
                $this->cliente->id,
                '100.00',
                'transferencia',
                $fatura->id,
            );
            $this->fail('RG não deve ser emitido para a AGT antes da homologação da alocação.');
        } catch (\DomainException $exception) {
            $this->assertStringContainsString('aguarda homologação', $exception->getMessage());
        }

        $this->assertDatabaseMissing('recibos', ['fatura_id' => $fatura->id, 'tipo_documento' => 'RG']);
    }

    public function test_rg_envia_payment_receipt_com_alocacao_de_todas_as_linhas(): void
    {
        $this->solicitarSerieReconciliada('FT');
        $this->solicitarSerieReconciliada('RG');
        DB::table('series')
            ->where('empresa_id', $this->empresa->id)
            ->update(['estado_agt' => 'U', 'metodo_faturacao_agt' => 'FESF', 'agt_sincronizada_em' => now()]);

        $faturas = app(FaturaService::class);
        $rascunho = $faturas->criarRascunho($this->empresa, $this->cliente, [
            ['descricao' => 'Serviço A', 'quantidade' => 1, 'preco_unitario' => '1000.00', 'taxa_iva' => 14, 'tax_point_date' => now()->toDateString()],
            ['descricao' => 'Serviço B', 'quantidade' => 1, 'preco_unitario' => '1000.00', 'taxa_iva' => 14, 'tax_point_date' => now()->toDateString()],
        ]);
        $fatura = $faturas->emitir($rascunho);

        $recibo = app(ReciboService::class)->emitirRegularizacao(
            $this->empresa->id,
            $this->cliente->id,
            '1000.00',
            'transferencia',
            $fatura->id,
        );

        $this->assertEquals([
            [
                'lineNo' => 1,
                'sourceDocumentNo' => $fatura->numero_documento,
                'sourceDocumentDate' => $fatura->data_emissao->format('Y-m-d'),
                'valor_sem_iva_centimos' => 43860,
                'valor_iva_centimos' => 6141,
                'valor_total_centimos' => 50001,
            ],
            [
                'lineNo' => 2,
                'sourceDocumentNo' => $fatura->numero_documento,
                'sourceDocumentDate' => $fatura->data_emissao->format('Y-m-d'),
                'valor_sem_iva_centimos' => 43859,
                'valor_iva_centimos' => 6140,
                'valor_total_centimos' => 49999,
            ],
        ], $this->valoresDasAlocacoes($recibo->alocacoes_fiscais));

        $resultado = app(AgtSubmissaoService::class)->enviarPendentes();

        $this->assertSame(2, $resultado['enviados']);

        $pedido = $this->pedidoPara('registarFactura')->data();
        $documento = collect($pedido['documents'])->firstWhere('documentType', 'RG');

        $this->assertNotNull($documento);
        $this->assertEquals([
            [
                'lineNo' => 1,
                'sourceDocumentID' => [
                    'OriginatingON' => $fatura->numero_documento,
                    'documentDate' => $fatura->data_emissao->format('Y-m-d'),
                ],
                'creditAmount' => 438.6,
            ],
            [
                'lineNo' => 2,
                'sourceDocumentID' => [
                    'OriginatingON' => $fatura->numero_documento,
                    'documentDate' => $fatura->data_emissao->format('Y-m-d'),
                ],
                'creditAmount' => 438.59,
            ],
        ], $documento['paymentReceipt']['sourceDocuments']);
        $this->assertEquals(122.81, $documento['documentTotals']['taxPayable']);
        $this->assertEquals(877.19, $documento['documentTotals']['netTotal']);
        $this->assertEquals(1000, $documento['documentTotals']['grossTotal']);
    }

    public function test_rg_parciais_alocam_sobre_o_saldo_restante_sem_exceder_linhas(): void
    {
        $this->solicitarSerieReconciliada('FT');
        $this->solicitarSerieReconciliada('RG');

        $faturas = app(FaturaService::class);
        $fatura = $faturas->emitir($faturas->criarRascunho($this->empresa, $this->cliente, [
            ['descricao' => 'Serviço A', 'quantidade' => 1, 'preco_unitario' => '1000.00', 'taxa_iva' => 14, 'tax_point_date' => now()->toDateString()],
            ['descricao' => 'Serviço B', 'quantidade' => 1, 'preco_unitario' => '1000.00', 'taxa_iva' => 14, 'tax_point_date' => now()->toDateString()],
        ]));

        $recibos = app(ReciboService::class);
        $primeiro = $recibos->emitirRegularizacao($this->empresa->id, $this->cliente->id, '1000.00', 'transferencia', $fatura->id);
        $segundo = $recibos->emitirRegularizacao($this->empresa->id, $this->cliente->id, '1000.00', 'transferencia', $fatura->id);

        $this->assertSame([43860, 43859], array_column($primeiro->alocacoes_fiscais, 'valor_sem_iva_centimos'));
        $this->assertSame([43859, 43860], array_column($segundo->alocacoes_fiscais, 'valor_sem_iva_centimos'));

        $acumulado = [];
        foreach ([$primeiro, $segundo] as $recibo) {
            foreach ($recibo->alocacoes_fiscais as $alocacao) {
                $lineNo = $alocacao['lineNo'];
                $acumulado[$lineNo] = ($acumulado[$lineNo] ?? 0) + $alocacao['valor_sem_iva_centimos'];
            }
        }

        $this->assertSame([1 => 87719, 2 => 87719], $acumulado);
        $this->assertLessThanOrEqual(100000, $acumulado[1]);
        $this->assertLessThanOrEqual(100000, $acumulado[2]);
    }

    public function test_rg_com_taxas_de_iva_mistas_aloca_base_e_imposto_por_linha(): void
    {
        // No XSD 1.01_01, TaxCode de movimento tributável aceita NOR;
        // a percentagem (incluindo 7%) é transportada separadamente em TaxPercentage.
        config([
            'faturacao.taxas_iva_permitidas' => [14.0, 7.0],
            'faturacao.agt.codigos_taxa' => ['14.00' => 'NOR', '7.00' => 'NOR'],
        ]);

        $this->solicitarSerieReconciliada('FT');
        $this->solicitarSerieReconciliada('RG');

        $faturas = app(FaturaService::class);
        $fatura = $faturas->emitir($faturas->criarRascunho($this->empresa, $this->cliente, [
            ['descricao' => 'Serviço normal', 'quantidade' => 1, 'preco_unitario' => '1000.00', 'taxa_iva' => 14, 'tax_point_date' => now()->toDateString()],
            ['descricao' => 'Serviço reduzido', 'quantidade' => 1, 'preco_unitario' => '1000.00', 'taxa_iva' => 7, 'tax_point_date' => now()->toDateString()],
        ]));

        $recibo = app(ReciboService::class)->emitirRegularizacao(
            $this->empresa->id,
            $this->cliente->id,
            '500.00',
            'transferencia',
            $fatura->id,
        );

        $this->assertEquals([
            [
                'lineNo' => 1,
                'tax_code' => 'NOR',
                'tax_type' => 'IVA',
                'tax_percentage' => '14.00',
                'sourceDocumentNo' => $fatura->numero_documento,
                'sourceDocumentDate' => $fatura->data_emissao->format('Y-m-d'),
                'tax_exemption_code' => null,
                'valor_iva_centimos' => 3168,
                'tax_exemption_reason' => null,
                'valor_total_centimos' => 25792,
                'valor_sem_iva_centimos' => 22624,
            ],
            [
                'lineNo' => 2,
                'tax_code' => 'NOR',
                'tax_type' => 'IVA',
                'tax_percentage' => '7.00',
                'sourceDocumentNo' => $fatura->numero_documento,
                'sourceDocumentDate' => $fatura->data_emissao->format('Y-m-d'),
                'tax_exemption_code' => null,
                'valor_iva_centimos' => 1584,
                'tax_exemption_reason' => null,
                'valor_total_centimos' => 24208,
                'valor_sem_iva_centimos' => 22624,
            ],
        ], $recibo->alocacoes_fiscais);

        $documento = app(AgtDocumentoBuilder::class)->construir($recibo);
        $this->assertSame('47.52', $documento['documentTotals']['taxPayable']->literal);
        $this->assertSame('452.48', $documento['documentTotals']['netTotal']->literal);
        $this->assertSame('500', $documento['documentTotals']['grossTotal']->literal);
        $this->assertSame(
            ['226.24', '226.24'],
            array_map(fn (NumeroJson $valor): string => $valor->literal, array_column($documento['paymentReceipt']['sourceDocuments'], 'creditAmount')),
        );
    }

    public function test_rg_legado_sem_snapshot_de_alocacao_nao_e_submetido(): void
    {
        $fatura = $this->emitirFatura();
        $this->solicitarSerieReconciliada('RG');

        config(['faturacao.agt.ativo' => false]);
        $recibo = app(ReciboService::class)->emitirRegularizacao(
            $this->empresa->id,
            $this->cliente->id,
            '100.00',
            'dinheiro',
            $fatura->id,
        );
        config(['faturacao.agt.ativo' => true]);

        $this->expectException(AgtException::class);
        $this->expectExceptionMessage('snapshot imutável de alocação por linha');

        app(AgtDocumentoBuilder::class)->construir($recibo);
    }

    public function test_documento_legado_com_produto_sem_classificacao_agt_fica_bloqueado(): void
    {
        config(['faturacao.agt.ativo' => false]);

        $this->solicitarSerieReconciliada('FT');
        $produto = Produto::create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'P-LEGADO',
            'nome' => 'Produto legado',
            'unidade' => 'UN',
            'preco_unitario' => '1000.00',
            'taxa_iva' => 14,
            'ativo' => true,
        ]);

        $servico = app(FaturaService::class);
        $fatura = $servico->criarRascunho($this->empresa, $this->cliente, [[
            'produto_id' => $produto->id,
            'descricao' => 'Produto legado',
            'quantidade' => 1,
            'preco_unitario' => 1000,
            'taxa_iva' => 14, 'tax_point_date' => now()->toDateString(),
        ]]);

        // Simula a linha de um documento legado ainda em rascunho.
        // Nunca se altera uma linha depois de a fatura estar emitida.
        DB::table('fatura_linhas')
            ->where('fatura_id', $fatura->id)
            ->update(['operation_type' => null]);

        $fatura = $servico->emitir($fatura);
        config(['faturacao.agt.ativo' => true]);

        $this->expectException(AgtException::class);
        $this->expectExceptionMessage('sem classificação AGT explícita');

        app(AgtDocumentoBuilder::class)->construir($fatura->fresh('linhas'));
    }

    public function test_tipo_de_operacao_da_linha_e_preservado_no_payload_agt(): void
    {
        $this->solicitarSerieReconciliada('FT');

        $servico = app(FaturaService::class);
        $fatura = $servico->criarRascunho($this->empresa, $this->cliente, [[
            'descricao' => 'Material de produção',
            'quantidade' => 1,
            'preco_unitario' => 1000,
            'taxa_iva' => 14, 'tax_point_date' => now()->toDateString(),
            'operation_type' => 'TB',
        ]]);
        $servico->emitir($fatura);

        app(AgtSubmissaoService::class)->enviarPendentes();

        $documento = $this->pedidoPara('registarFactura')->data()['documents'][0];

        $this->assertSame('TB', $documento['lines'][0]['operationType']);
    }

    public function test_desconto_da_linha_e_enviado_com_preco_base_e_settlement_amount(): void
    {
        $this->solicitarSerieReconciliada('FT');

        $servico = app(FaturaService::class);
        $fatura = $servico->criarRascunho($this->empresa, $this->cliente, [[
            'descricao' => 'Serviço com desconto',
            'quantidade' => 2,
            'preco_unitario_base' => '1000.00',
            'preco_unitario' => '900.00',
            'taxa_iva' => 14, 'tax_point_date' => now()->toDateString(),
            'operation_type' => 'SG',
        ]]);
        $servico->emitir($fatura);

        app(AgtSubmissaoService::class)->enviarPendentes();

        $linha = $this->pedidoPara('registarFactura')->data()['documents'][0]['lines'][0];

        $this->assertEqualsWithDelta(1000.00, $linha['unitPriceBase'], 0.0001);
        $this->assertEqualsWithDelta(900.00, $linha['unitPrice'], 0.0001);
        $this->assertEqualsWithDelta(200.00, $linha['settlementAmount'], 0.0001);
    }

    public function test_estado_valido_e_invalido_sao_registados(): void
    {
        $this->emitirFatura();
        app(AgtSubmissaoService::class)->enviarPendentes();

        $this->respostaEstado = [
            'resultCode' => '0',
            'documentStatusList' => [['documentNo' => 'FT FT6325S2C/1', 'documentStatus' => 'V']],
        ];

        $res = app(AgtSubmissaoService::class)->consultarEstados();

        $this->assertSame(1, $res['validos']);
        $this->assertSame('valido', AgtSubmissao::query()->firstOrFail()->estado);
        $this->assertNotNull(AgtSubmissao::query()->firstOrFail()->validado_em);
    }

    public function test_documento_invalido_guarda_os_erros_da_agt(): void
    {
        $this->emitirFatura();
        app(AgtSubmissaoService::class)->enviarPendentes();

        $this->respostaEstado = [
            'resultCode' => '2',
            'documentStatusList' => [[
                'documentNo' => 'FT FT6325S2C/1',
                'documentStatus' => 'I',
                'errorList' => [['errorCode' => 'E22', 'errorDescription' => 'Total de impostos não coincide']],
            ]],
        ];

        app(AgtSubmissaoService::class)->consultarEstados();

        $submissao = AgtSubmissao::query()->firstOrFail();
        $this->assertSame('invalido', $submissao->estado);
        $this->assertSame('E22', $submissao->erros[0]['codigo']);
    }

    public function test_processamento_em_curso_nao_e_consultado_de_novo_antes_do_intervalo(): void
    {
        $this->emitirFatura();
        $servico = app(AgtSubmissaoService::class);
        $servico->enviarPendentes();

        $servico->consultarEstados();
        $servico->consultarEstados();

        $consultas = collect(Http::recorded())->filter(fn ($par) => str_contains($par[0]->url(), 'obterEstado'));
        $this->assertCount(1, $consultas);
        $this->assertSame('enviado', AgtSubmissao::query()->firstOrFail()->estado);
    }

    public function test_pedido_de_estado_leva_jws_signature_do_emissor(): void
    {
        $this->emitirFatura();
        $servico = app(AgtSubmissaoService::class);
        $servico->enviarPendentes();
        $servico->consultarEstados();

        $dados = $this->pedidoPara('obterEstado')->data();

        $this->assertSame('202500000010689', $dados['requestID']);
        $this->assertArrayNotHasKey('signatureVersion', $dados['softwareInfo']['softwareInfoDetail']);
        $this->assertSame(
            Jws::canonico($dados['softwareInfo']['softwareInfoDetail']),
            Jws::payload($dados['softwareInfo']['jwsSoftwareSignature']),
        );
        $this->assertSame(
            '{"taxRegistrationNumber":"5001636863","requestID":"202500000010689"}',
            Jws::payload($dados['jwsSignature']),
        );
    }

    public function test_rejeicao_por_documento_persiste_todas_as_decisoes_do_lote_atomicamente(): void
    {
        $primeira = $this->emitirFatura();
        $segunda = $this->emitirFatura();
        $this->respostaRegistar = ['errorList' => [[
            'idError' => 'E16',
            'descriptionError' => 'Soma a crédito inválida',
            'documentNo' => $primeira->numero_documento,
        ]]];

        AgtSubmissao::updating(function (AgtSubmissao $submissao): void {
            $alterados = array_keys($submissao->getDirty());
            if (array_intersect($alterados, ['estado', 'erros', 'tentativas', 'submission_uuid', 'submission_timestamp', 'submission_payload_hash']) !== []) {
                $this->assertGreaterThan(0, DB::transactionLevel());
            }
        });

        $resultado = app(AgtSubmissaoService::class)->enviarPendentes();
        $submissoes = AgtSubmissao::query()->orderBy('id')->get();

        $this->assertSame(1, $resultado['rejeitados']);
        $this->assertCount(2, $submissoes);
        $this->assertSame(AgtSubmissao::REJEITADO, $submissoes[0]->estado);
        $this->assertSame('E16', $submissoes[0]->erros[0]['codigo']);
        $this->assertNull($submissoes[1]->submission_uuid);
        $this->assertNull($submissoes[1]->submission_timestamp);
        $this->assertNull($submissoes[1]->submission_payload_hash);
        $this->assertSame(AgtSubmissao::PENDENTE, $submissoes[1]->estado);
    }

    public function test_resposta_agt_mista_preserva_erros_e_bloqueia_todo_o_lote(): void
    {
        $primeira = $this->emitirFatura();
        $segunda = $this->emitirFatura();
        $this->respostaRegistar = ['errorList' => [
            ['idError' => 'E01', 'descriptionError' => 'Pedido inválido'],
            ['idError' => 'E16', 'descriptionError' => 'Documento inválido', 'documentNo' => $primeira->numero_documento],
        ]];

        $resultado = app(AgtSubmissaoService::class)->enviarPendentes();
        $submissoes = AgtSubmissao::query()->orderBy('id')->get();

        $this->assertSame(2, $resultado['erros']);
        $this->assertCount(2, $submissoes);
        foreach ($submissoes as $submissao) {
            $this->assertSame(AgtSubmissao::AGUARDA_INTERVENCAO, $submissao->estado);
            $this->assertSame(['RESPOSTA_AGT_MISTA', 'E01', 'E16'], array_column($submissao->erros, 'codigo'));
            $this->assertNotNull($submissao->submission_uuid);
            $this->assertNotNull($submissao->submission_timestamp);
            $this->assertNotNull($submissao->submission_payload_hash);
        }
    }

    public function test_erro_agt_de_documento_que_nao_pertence_ao_lote_bloqueia_reenvio(): void
    {
        $this->emitirFatura();
        $this->respostaRegistar = ['errorList' => [[
            'idError' => 'E16',
            'descriptionError' => 'Documento não reconhecido no lote',
            'documentNo' => 'FT-DOCUMENTO-EXTERNO/99',
        ]]];

        $resultado = app(AgtSubmissaoService::class)->enviarPendentes();
        $submissao = AgtSubmissao::query()->firstOrFail();

        $this->assertSame(1, $resultado['erros']);
        $this->assertSame(AgtSubmissao::AGUARDA_INTERVENCAO, $submissao->estado);
        $this->assertSame('DOCUMENTO_AGT_DESCONHECIDO', $submissao->erros[0]['codigo']);
        $this->assertNotNull($submissao->submission_uuid);
        $this->assertNotNull($submissao->submission_timestamp);
        $this->assertNotNull($submissao->submission_payload_hash);
    }

    public function test_resposta_agt_malformada_nao_e_classificada_como_falha_de_rede(): void
    {
        $this->emitirFatura();
        $this->respostaRegistar = ['errorList' => 'formato-invalido'];

        $resultado = app(AgtSubmissaoService::class)->enviarPendentes();
        $submissao = AgtSubmissao::query()->firstOrFail();

        $this->assertSame(1, $resultado['erros']);
        $this->assertSame(AgtSubmissao::AGUARDA_INTERVENCAO, $submissao->estado);
        $this->assertSame('RESPOSTA_AGT_INVALIDA', $submissao->erros[0]['codigo']);
        $this->assertNotNull($submissao->submission_uuid);
        $this->assertNotNull($submissao->submission_timestamp);
        $this->assertNotNull($submissao->submission_payload_hash);
    }

    public function test_request_id_em_resposta_http_erro_nao_confirma_aceitacao_agt(): void
    {
        $this->emitirFatura();
        $this->httpStatusRegistar = 502;
        $this->respostaRegistar = ['requestID' => '202500000099999'];

        $resultado = app(AgtSubmissaoService::class)->enviarPendentes();
        $submissao = AgtSubmissao::query()->firstOrFail();

        $this->assertSame(1, $resultado['erros']);
        $this->assertSame(AgtSubmissao::AGUARDA_INTERVENCAO, $submissao->estado);
        $this->assertSame('RESPOSTA_AGT_INVALIDA', $submissao->erros[0]['codigo']);
        $this->assertNotNull($submissao->submission_uuid);
        $this->assertNull($submissao->request_id);
    }

    public function test_request_id_nao_string_em_resposta_http_200_nao_confirma_aceitacao_agt(): void
    {
        $this->emitirFatura();
        $this->respostaRegistar = ['requestID' => ['202500000099999']];

        $resultado = app(AgtSubmissaoService::class)->enviarPendentes();
        $submissao = AgtSubmissao::query()->firstOrFail();

        $this->assertSame(1, $resultado['erros']);
        $this->assertSame(AgtSubmissao::AGUARDA_INTERVENCAO, $submissao->estado);
        $this->assertSame('RESPOSTA_AGT_INVALIDA', $submissao->erros[0]['codigo']);
        $this->assertNotNull($submissao->submission_uuid);
        $this->assertNull($submissao->request_id);
    }

    public function test_request_id_com_mais_de_15_caracteres_nao_confirma_aceitacao_agt(): void
    {
        $this->emitirFatura();
        $this->respostaRegistar = ['requestID' => '2025000000999999'];

        $resultado = app(AgtSubmissaoService::class)->enviarPendentes();
        $submissao = AgtSubmissao::query()->firstOrFail();

        $this->assertSame(1, $resultado['erros']);
        $this->assertSame(AgtSubmissao::AGUARDA_INTERVENCAO, $submissao->estado);
        $this->assertSame('RESPOSTA_AGT_INVALIDA', $submissao->erros[0]['codigo']);
        $this->assertNotNull($submissao->submission_uuid);
        $this->assertNull($submissao->request_id);
    }

    public function test_falha_transitoria_persiste_tentativas_do_lote_atomicamente(): void
    {
        $this->emitirFatura();
        $this->emitirFatura();
        config(['faturacao.agt.max_tentativas' => 1]);
        $this->falharRede = true;

        AgtSubmissao::updating(function (AgtSubmissao $submissao): void {
            if (array_key_exists('tentativas', $submissao->getDirty())) {
                $this->assertGreaterThan(0, DB::transactionLevel());
            }
        });

        $resultado = app(AgtSubmissaoService::class)->enviarPendentes();
        $submissoes = AgtSubmissao::query()->orderBy('id')->get();

        $this->assertSame(2, $resultado['erros']);
        $this->assertCount(2, $submissoes);
        foreach ($submissoes as $submissao) {
            $this->assertSame(AgtSubmissao::ERRO, $submissao->estado);
            $this->assertSame(1, $submissao->tentativas);
            $this->assertSame('REDE', $submissao->erros[0]['codigo']);
        }
    }

    public function test_consulta_pendente_actualiza_todo_o_lote_na_mesma_transaccao(): void
    {
        $this->emitirFatura();
        $this->emitirFatura();
        $servico = app(AgtSubmissaoService::class);
        $servico->enviarPendentes();
        AgtSubmissao::query()->update(['ultima_consulta_em' => null]);

        AgtSubmissao::updating(function (AgtSubmissao $submissao): void {
            if (array_key_exists('ultima_consulta_em', $submissao->getDirty())) {
                $this->assertGreaterThan(0, DB::transactionLevel());
            }
        });

        $resultado = $servico->consultarEstados();

        $this->assertSame(2, $resultado['pendentes']);
        $this->assertSame(2, AgtSubmissao::query()->whereNotNull('ultima_consulta_em')->count());
        $this->assertSame(2, AgtSubmissao::query()->where('estado', AgtSubmissao::ENVIADO)->count());
    }

    public function test_rejeicao_por_documento_marca_so_esse_documento(): void
    {
        $this->respostaRegistar = ['errorList' => [['idError' => 'E16', 'descriptionError' => 'Soma a crédito inválida', 'documentNo' => 'FT FT6325S2C/1']]];
        $this->emitirFatura();

        $res = app(AgtSubmissaoService::class)->enviarPendentes();

        $this->assertSame(1, $res['rejeitados']);
        $submissao = AgtSubmissao::query()->firstOrFail();
        $this->assertSame('rejeitado', $submissao->estado);
        $this->assertSame('E16', $submissao->erros[0]['codigo']);
        $this->assertSame('FT FT6325S2C/1', $submissao->erros[0]['documento']);
    }

    public function test_falha_de_rede_mantem_pendente_e_conta_tentativas(): void
    {
        $this->emitirFatura();

        $this->falharRede = true;
        app(AgtSubmissaoService::class)->enviarPendentes();

        $submissao = AgtSubmissao::query()->firstOrFail();
        $this->assertSame('pendente', $submissao->estado);
        $this->assertSame(1, $submissao->tentativas);
        $this->assertNotEmpty($submissao->submission_uuid);
        $this->assertNotNull($submissao->submission_timestamp);
        $this->assertNull($submissao->enviado_em);
    }

    public function test_retentativa_de_rede_reutiliza_uuid_e_timestamp_originais(): void
    {
        $this->emitirFatura();
        $servico = app(AgtSubmissaoService::class);

        $this->falharRede = true;
        $servico->enviarPendentes();

        $submissao = AgtSubmissao::query()->firstOrFail();
        $uuidOriginal = $submissao->submission_uuid;
        $timestampOriginal = $submissao->submission_timestamp->copy();

        $this->falharRede = false;
        $servico->enviarPendentes();

        $submissao->refresh();
        $this->assertSame(AgtSubmissao::ENVIADO, $submissao->estado);
        $this->assertSame($uuidOriginal, $submissao->submission_uuid);
        $this->assertTrue($timestampOriginal->equalTo($submissao->submission_timestamp));
        $this->assertNotNull($submissao->enviado_em);

        $pedidos = collect(Http::recorded())
            ->map(fn ($par) => $par[0])
            ->filter(fn (Request $pedido) => str_contains($pedido->url(), 'registarFactura'));
        $ultimo = $pedidos->last();

        $this->assertSame($uuidOriginal, $ultimo->data()['submissionUUID']);
        $this->assertSame($timestampOriginal->copy()->utc()->format('Y-m-d\\TH:i:s\\Z'), $ultimo->data()['submissionTimeStamp']);
    }

    public function test_payload_divergente_nao_reutiliza_o_mesmo_uuid(): void
    {
        $this->emitirFatura();
        $this->falharRede = true;
        app(AgtSubmissaoService::class)->enviarPendentes();

        $submissao = AgtSubmissao::query()->firstOrFail();
        $submissao->update(['submission_payload_hash' => str_repeat('0', 64)]);
        $pedidosAntes = count(Http::recorded());

        $this->falharRede = false;
        app(AgtSubmissaoService::class)->enviarPendentes();

        $submissao->refresh();
        $this->assertSame(AgtSubmissao::AGUARDA_INTERVENCAO, $submissao->estado);
        $this->assertSame('PAYLOAD_DIVERGENTE', $submissao->erros[0]['codigo']);
        $this->assertCount($pedidosAntes, Http::recorded(), 'Um payload diferente nunca deve ser reenviado com o UUID antigo.');
    }

    public function test_documento_que_nao_pode_ir_para_a_agt_fica_em_erro_sem_bloquear_o_envio(): void
    {
        $this->emitirFatura();

        // Taxa sem código de imposto AGT configurado: o documento não pode ser montado.
        config(['faturacao.agt.codigos_taxa' => []]);

        $res = app(AgtSubmissaoService::class)->enviarPendentes();

        $this->assertSame(1, $res['erros']);
        $submissao = AgtSubmissao::query()->firstOrFail();
        $this->assertSame('erro', $submissao->estado);
        $this->assertSame('LOCAL', $submissao->erros[0]['codigo']);
        $this->assertStringContainsString('codigos_taxa', $submissao->erros[0]['descricao']);
    }

    public function test_marcar_sem_resposta_actualiza_todas_as_submissoes_atomicamente(): void
    {
        $this->emitirFatura();
        $this->emitirFatura();
        $servico = app(AgtSubmissaoService::class);
        $servico->enviarPendentes();
        AgtSubmissao::query()->update(['enviado_em' => now()->subHours(25)]);

        DB::listen(function (QueryExecuted $query): void {
            if (str_starts_with(strtolower(ltrim($query->sql)), 'update')
                && str_contains($query->sql, 'agt_submissoes')) {
                $this->assertGreaterThan(0, DB::transactionLevel());
            }
        });

        $this->assertSame(2, $servico->marcarSemResposta());
        $this->assertSame(2, AgtSubmissao::query()->where('estado', AgtSubmissao::AGUARDA_INTERVENCAO)->count());
        $comErroSemResposta = AgtSubmissao::query()->get()
            ->filter(fn (AgtSubmissao $submissao) => ($submissao->erros[0]['codigo'] ?? null) === 'SEM_RESPOSTA');

        $this->assertCount(2, $comErroSemResposta);
    }

    public function test_marcar_sem_resposta_nao_altera_um_estado_final_ja_registado(): void
    {
        $this->emitirFatura();
        $servico = app(AgtSubmissaoService::class);
        $servico->enviarPendentes();

        $submissao = AgtSubmissao::query()->firstOrFail();
        $submissao->update([
            'estado' => AgtSubmissao::VALIDO,
            'validado_em' => now(),
            'enviado_em' => now()->subHours(25),
            'erros' => null,
        ]);

        $this->assertSame(0, $servico->marcarSemResposta());

        $submissao->refresh();
        $this->assertSame(AgtSubmissao::VALIDO, $submissao->estado);
        $this->assertNotNull($submissao->validado_em);
        $this->assertNull($submissao->erros);
    }

    public function test_enviado_sem_resposta_ha_muito_tempo_fica_a_aguardar_intervencao(): void
    {
        $this->emitirFatura();
        app(AgtSubmissaoService::class)->enviarPendentes();
        AgtSubmissao::query()->update(['enviado_em' => now()->subHours(25)]);

        app(AgtSubmissaoService::class)->consultarEstados();

        $submissao = AgtSubmissao::query()->firstOrFail();
        $this->assertSame(AgtSubmissao::AGUARDA_INTERVENCAO, $submissao->estado);
        $this->assertSame('SEM_RESPOSTA', $submissao->erros[0]['codigo']);
    }

    public function test_submissao_a_aguardar_intervencao_com_request_id_continua_a_ser_consultada(): void
    {
        $this->emitirFatura();
        $servico = app(AgtSubmissaoService::class);
        $servico->enviarPendentes();
        AgtSubmissao::query()->update(['enviado_em' => now()->subHours(25)]);

        $this->respostaEstado = [
            'resultCode' => '0',
            'documentStatusList' => [['documentNo' => 'FT FT6325S2C/1', 'documentStatus' => 'V']],
        ];

        $res = $servico->consultarEstados();

        $this->assertSame(1, $res['validos']);
        $this->assertSame(AgtSubmissao::VALIDO, AgtSubmissao::query()->firstOrFail()->estado);
    }

    public function test_estado_documental_desconhecido_nao_e_classificado_como_invalido(): void
    {
        $this->emitirFatura();
        $servico = app(AgtSubmissaoService::class);
        $servico->enviarPendentes();
        $submissao = AgtSubmissao::query()->firstOrFail();
        $requestIdOriginal = $submissao->request_id;

        $this->respostaEstado = [
            'resultCode' => '0',
            'documentStatusList' => [['documentNo' => $submissao->documento_no, 'documentStatus' => 'X']],
        ];

        $resultado = $servico->consultarEstados();
        $submissao->refresh();

        $this->assertSame(1, $resultado['erros']);
        $this->assertSame(AgtSubmissao::AGUARDA_INTERVENCAO, $submissao->estado);
        $this->assertSame('RESPOSTA_AGT_INCONSISTENTE', $submissao->erros[0]['codigo']);
        $this->assertSame($requestIdOriginal, $submissao->request_id);
        $this->assertFalse($submissao->confirmadoFiscalmente());
    }

    public function test_documento_invalido_sem_lista_de_erros_nao_e_confirmado_como_rejeitado(): void
    {
        $this->emitirFatura();
        $servico = app(AgtSubmissaoService::class);
        $servico->enviarPendentes();
        $submissao = AgtSubmissao::query()->firstOrFail();
        $requestIdOriginal = $submissao->request_id;

        $this->respostaEstado = [
            'resultCode' => '2',
            'documentStatusList' => [['documentNo' => $submissao->documento_no, 'documentStatus' => 'I', 'errorList' => []]],
        ];

        $resultado = $servico->consultarEstados();
        $submissao->refresh();

        $this->assertSame(1, $resultado['erros']);
        $this->assertSame(AgtSubmissao::AGUARDA_INTERVENCAO, $submissao->estado);
        $this->assertSame('RESPOSTA_AGT_INCONSISTENTE', $submissao->erros[0]['codigo']);
        $this->assertSame($requestIdOriginal, $submissao->request_id);
    }

    public function test_consulta_agt_nao_faz_pedido_http_quando_o_lock_do_request_id_ja_esta_ocupado(): void
    {
        $this->emitirFatura();
        $servico = app(AgtSubmissaoService::class);
        $servico->enviarPendentes();

        $submissao = AgtSubmissao::query()->firstOrFail();
        $chave = 'agt-consultar-'.$submissao->empresa_id.'-'.hash('sha256', (string) $submissao->request_id);
        $lock = Cache::lock($chave, 60);
        $this->assertTrue($lock->get());

        try {
            $resultado = $servico->consultarEstados();

            $consultas = collect(Http::recorded())
                ->filter(fn ($par) => str_contains($par[0]->url(), 'obterEstado'))
                ->count();

            $this->assertSame(1, $resultado['pendentes']);
            $this->assertSame(0, $consultas, 'Um worker que não obteve o lock não deve chamar obterEstado.');
        } finally {
            $lock->release();
        }
    }

    public function test_resposta_tardia_nao_substitui_estado_terminal_gravado_durante_a_consulta(): void
    {
        $this->emitirFatura();
        $servico = app(AgtSubmissaoService::class);
        $servico->enviarPendentes();

        $submissao = AgtSubmissao::query()->firstOrFail();

        // Simula uma transição terminal concorrente enquanto a chamada HTTP está em curso.
        Http::fake([
            '*obterEstado' => function () use ($submissao) {
                AgtSubmissao::query()->whereKey($submissao->id)->update([
                    'estado' => AgtSubmissao::CANCELADO_AGT,
                    'erros' => json_encode([['codigo' => 'CANCELAMENTO_CONCORRENTE', 'descricao' => 'Estado terminal concorrente.']], JSON_THROW_ON_ERROR),
                ]);

                return Http::response([
                    'resultCode' => 0,
                    'documentStatusList' => [[
                        'documentNo' => $submissao->documento_no,
                        'documentStatus' => 'V',
                    ]],
                ], 200);
            },
        ]);

        $resultado = $servico->consultarEstados();

        $submissao->refresh();

        $this->assertSame(0, $resultado['validos']);
        $this->assertSame(AgtSubmissao::CANCELADO_AGT, $submissao->estado);
        $this->assertSame('CANCELAMENTO_CONCORRENTE', $submissao->erros[0]['codigo']);
    }

    public function test_resultado_9_da_agt_fica_em_estado_terminal_sem_reenvio(): void
    {
        $this->emitirFatura();
        $servico = app(AgtSubmissaoService::class);
        $servico->enviarPendentes();

        $submissao = AgtSubmissao::query()->firstOrFail();
        $requestIdOriginal = $submissao->request_id;
        $this->assertNotEmpty($requestIdOriginal);

        $this->respostaEstado = ['resultCode' => '9'];
        $resultado = $servico->consultarEstados();

        $submissao->refresh();
        $this->assertSame(1, $resultado['erros']);
        $this->assertSame(AgtSubmissao::CANCELADO_AGT, $submissao->estado);
        $this->assertSame('E99', $submissao->erros[0]['codigo']);
        $this->assertSame($requestIdOriginal, $submissao->request_id);
        $this->assertSame('Processamento cancelado pela AGT — reconciliação manual necessária', $submissao->rotulo());
        $this->assertFalse($submissao->confirmadoFiscalmente());

        $consultasAntes = collect(Http::recorded())->filter(fn ($par) => str_contains($par[0]->url(), 'obterEstado'))->count();
        $resultadoSeguinte = $servico->consultarEstados();
        $consultasDepois = collect(Http::recorded())->filter(fn ($par) => str_contains($par[0]->url(), 'obterEstado'))->count();
        $this->assertSame(0, $resultadoSeguinte['erros']);
        $this->assertSame($consultasAntes, $consultasDepois, 'Um pedido cancelado é terminal e não volta a ser consultado automaticamente.');

        try {
            $servico->reenviar($submissao);
            $this->fail('Um pedido cancelado pela AGT não pode ser reenviado automaticamente nem pelo fluxo de reenvio técnico.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('sem requestID', $e->getMessage());
        }

        $envios = collect(Http::recorded())->filter(fn ($par) => str_contains($par[0]->url(), 'registarFactura'))->count();
        $this->assertSame(1, $envios, 'O cancelamento não pode originar uma segunda submissão fiscal.');
    }

    public function test_erro_de_consulta_com_request_id_pode_ser_recuperado_sem_novo_envio(): void
    {
        $this->emitirFatura();
        $servico = app(AgtSubmissaoService::class);
        $servico->enviarPendentes();

        // E95 é uma falha da consulta, não uma rejeição fiscal do documento.
        $this->httpStatusEstado = 422;
        $this->respostaEstado = ['errorCode' => 'E95'];
        $servico->consultarEstados();

        $submissao = AgtSubmissao::query()->firstOrFail();
        $this->assertSame(AgtSubmissao::AGUARDA_INTERVENCAO, $submissao->estado);
        $this->assertSame('E95', $submissao->erros[0]['codigo']);
        $this->assertSame('202500000010689', $submissao->request_id);

        // Após corrigir a configuração do emissor, consulta-se o mesmo requestID.
        $this->httpStatusEstado = 200;
        $this->respostaEstado = [
            'resultCode' => '0',
            'documentStatusList' => [['documentNo' => $submissao->documento_no, 'documentStatus' => 'V']],
        ];
        $submissao->update(['ultima_consulta_em' => now()->subMinutes(2)]);

        $resultado = $servico->consultarEstados();

        $this->assertSame(1, $resultado['validos']);
        $this->assertSame(AgtSubmissao::VALIDO, $submissao->fresh()->estado);
        $this->assertSame('202500000010689', $submissao->fresh()->request_id);
        $this->assertSame(1, collect(Http::recorded())->filter(fn ($par) => str_contains($par[0]->url(), 'registarFactura'))->count());
    }

    public function test_enviado_recentemente_continua_a_aguardar_a_agt(): void
    {
        $this->emitirFatura();
        app(AgtSubmissaoService::class)->enviarPendentes();

        app(AgtSubmissaoService::class)->consultarEstados();

        $this->assertSame(AgtSubmissao::ENVIADO, AgtSubmissao::query()->firstOrFail()->estado);
    }

    public function test_falha_de_rede_na_consulta_nao_rebenta_e_mantem_enviado(): void
    {
        $this->emitirFatura();
        app(AgtSubmissaoService::class)->enviarPendentes();

        $this->falharRedeEstado = true;
        $res = app(AgtSubmissaoService::class)->consultarEstados();

        $this->assertSame(1, $res['pendentes']);
        $this->assertSame(AgtSubmissao::ENVIADO, AgtSubmissao::query()->firstOrFail()->estado);
    }

    public function test_reenviar_aceita_erro_tecnico_e_volta_a_pendente(): void
    {
        $this->emitirFatura();
        $submissao = AgtSubmissao::query()->firstOrFail();
        $submissao->update(['estado' => AgtSubmissao::ERRO, 'tentativas' => 3, 'erros' => [['codigo' => 'REDE', 'descricao' => 'timeout']]]);

        $nova = app(AgtSubmissaoService::class)->reenviar($submissao);

        $this->assertSame(AgtSubmissao::PENDENTE, $nova->estado);
        $this->assertSame(0, $nova->tentativas);
        $this->assertSame(1, app(AgtSubmissaoService::class)->enviarPendentes()['enviados']);
    }

    public function test_erro_local_sem_request_id_nao_pode_ser_reenviado(): void
    {
        $this->emitirFatura();
        $submissao = AgtSubmissao::query()->firstOrFail();
        $submissao->update([
            'estado' => AgtSubmissao::ERRO,
            'erros' => [['codigo' => 'LOCAL', 'descricao' => 'Documento sem configuração fiscal.']],
        ]);

        $servico = app(AgtSubmissaoService::class);

        $this->assertFalse($servico->aguardamIntervencao()->contains('id', $submissao->id));

        try {
            $servico->reenviar($submissao);
            $this->fail('Um erro local de construção do documento não pode ser tratado como falha de rede.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Só se pode reenviar uma submissão em erro técnico', $e->getMessage());
        }

        $this->assertSame(AgtSubmissao::ERRO, $submissao->fresh()->estado);
        $this->assertSame('LOCAL', $submissao->fresh()->erros[0]['codigo']);
    }

    public function test_submissao_com_request_id_nao_pode_ser_reenviada(): void
    {
        $this->emitirFatura();
        $servico = app(AgtSubmissaoService::class);
        $servico->enviarPendentes();

        $submissao = AgtSubmissao::query()->firstOrFail();

        try {
            $servico->reenviar($submissao);
            $this->fail('Uma submissão com requestID não pode ser enviada de novo.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('consulta o estado original', $e->getMessage());
        }

        $this->assertSame(AgtSubmissao::ENVIADO, $submissao->fresh()->estado);
    }

    public function test_documento_invalido_ou_rejeitado_nao_pode_ser_reenviado(): void
    {
        $this->emitirFatura();
        $submissao = AgtSubmissao::query()->firstOrFail();

        foreach ([AgtSubmissao::INVALIDO, AgtSubmissao::REJEITADO, AgtSubmissao::VALIDO, AgtSubmissao::PENDENTE] as $estado) {
            $submissao->update(['estado' => $estado]);

            try {
                app(AgtSubmissaoService::class)->reenviar($submissao);
                $this->fail("Reenvio de '{$estado}' devia ser recusado.");
            } catch (\DomainException $e) {
                $this->assertStringContainsString('Só se pode reenviar uma submissão em erro técnico', $e->getMessage());
            }
        }
    }

    /** Leva a submissão a PAYLOAD_DIVERGENTE pelo caminho real: timeout, corpo que muda, nova tentativa. */
    protected function submissaoComPayloadDivergente(): AgtSubmissao
    {
        $this->emitirFatura();
        $servico = app(AgtSubmissaoService::class);

        $this->falharRede = true;
        $servico->enviarPendentes();

        AgtSubmissao::query()->firstOrFail()->update(['submission_payload_hash' => str_repeat('0', 64)]);

        $this->falharRede = false;
        $servico->enviarPendentes();

        $submissao = AgtSubmissao::query()->firstOrFail();
        $this->assertSame(AgtSubmissao::AGUARDA_INTERVENCAO, $submissao->estado);
        $this->assertSame('PAYLOAD_DIVERGENTE', $submissao->erros[0]['codigo']);

        return $submissao;
    }

    public function test_payload_divergente_pode_ser_reenviado_com_uuid_novo(): void
    {
        $submissao = $this->submissaoComPayloadDivergente();
        $uuidAntigo = $submissao->submission_uuid;
        $servico = app(AgtSubmissaoService::class);

        $nova = $servico->reenviar($submissao, true);

        $this->assertSame(AgtSubmissao::PENDENTE, $nova->estado);
        $this->assertNull($nova->submission_uuid);
        $this->assertNull($nova->submission_timestamp);
        $this->assertNull($nova->submission_payload_hash);
        $this->assertNull($nova->request_id);
        $this->assertNull($nova->erros);
        $this->assertSame(0, $nova->tentativas);

        $this->assertSame(1, $servico->enviarPendentes()['enviados']);

        $enviada = AgtSubmissao::query()->firstOrFail();
        $this->assertSame(AgtSubmissao::ENVIADO, $enviada->estado);
        $this->assertNotNull($enviada->request_id);
        $this->assertNotSame($uuidAntigo, $enviada->submission_uuid);

        $ultimo = collect(Http::recorded())
            ->map(fn ($par) => $par[0])
            ->filter(fn (Request $pedido) => str_contains($pedido->url(), 'registarFactura'))
            ->last();

        $this->assertSame($enviada->submission_uuid, $ultimo->data()['submissionUUID']);
        $this->assertNotSame($uuidAntigo, $ultimo->data()['submissionUUID']);
    }

    public function test_a_aguardar_intervencao_com_request_id_ou_por_outro_motivo_nao_se_reenvia(): void
    {
        $this->emitirFatura();
        $servico = app(AgtSubmissaoService::class);
        $servico->enviarPendentes();

        AgtSubmissao::query()->update(['enviado_em' => now()->subHours(25)]);
        $servico->consultarEstados();

        $submissao = AgtSubmissao::query()->firstOrFail();
        $this->assertSame(AgtSubmissao::AGUARDA_INTERVENCAO, $submissao->estado);
        $this->assertNotNull($submissao->request_id);

        try {
            $servico->reenviar($submissao);
            $this->fail('Com requestID a AGT já conhece o pedido: consulta-se, não se reenvia.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('consulta o estado original', $e->getMessage());
        }

        // Sem requestID, mas por um motivo que não é PAYLOAD_DIVERGENTE: também recusado.
        $submissao->update(['request_id' => null]);

        $this->expectException(\DomainException::class);

        $servico->reenviar($submissao->fresh());
    }

    public function test_aguardam_intervencao_lista_so_o_que_o_reenvio_aceita(): void
    {
        $this->emitirFatura();
        $submissao = AgtSubmissao::query()->firstOrFail();
        $servico = app(AgtSubmissaoService::class);

        $casos = [
            [AgtSubmissao::ERRO, null, 'REDE', 1],
            [AgtSubmissao::AGUARDA_INTERVENCAO, null, 'PAYLOAD_DIVERGENTE', 1],
            [AgtSubmissao::AGUARDA_INTERVENCAO, null, 'SEM_RESPOSTA', 0],
            [AgtSubmissao::ERRO, '202500000010689', 'E99', 0],
            [AgtSubmissao::ENVIADO, '202500000010689', null, 0],
            [AgtSubmissao::PENDENTE, null, null, 0],
        ];

        foreach ($casos as [$estado, $requestId, $codigo, $esperadas]) {
            $submissao->update([
                'estado' => $estado,
                'request_id' => $requestId,
                'erros' => $codigo === null ? null : [['codigo' => $codigo, 'descricao' => 'teste']],
            ]);

            $this->assertCount($esperadas, $servico->aguardamIntervencao(), "{$estado} / {$codigo}");
        }

        $submissao->update(['estado' => AgtSubmissao::ERRO, 'request_id' => null, 'erros' => [['codigo' => 'REDE', 'descricao' => 'timeout']]]);

        $this->assertCount(1, $servico->aguardamIntervencao($this->empresa->id));
        $this->assertCount(0, $servico->aguardamIntervencao($this->empresa->id + 1));
    }

    public function test_payload_divergente_exige_confirmacao_explicita_no_servico(): void
    {
        $submissao = $this->submissaoComPayloadDivergente();
        $servico = app(AgtSubmissaoService::class);

        try {
            $servico->reenviar($submissao);
            $this->fail('Devia recusar o reenvio sem confirmação.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('pode já ter sido aceite', $e->getMessage());
        }

        $this->assertSame(AgtSubmissao::AGUARDA_INTERVENCAO, $submissao->fresh()->estado);
        $this->assertSame($submissao->submission_uuid, $submissao->fresh()->submission_uuid);
    }

    public function test_comando_lista_as_paradas_e_reenvia_por_id(): void
    {
        $this->emitirFatura();
        $submissao = AgtSubmissao::query()->firstOrFail();

        $this->assertSame(0, Artisan::call('faturacao:agt-reenviar'));
        $this->assertStringContainsString('Nenhuma submissão', Artisan::output());

        $submissao->update(['estado' => AgtSubmissao::ERRO, 'tentativas' => 5, 'erros' => [['codigo' => 'REDE', 'descricao' => 'timeout']]]);

        $this->assertSame(0, Artisan::call('faturacao:agt-reenviar'));
        $this->assertStringContainsString('FT FT6325S2C/1', Artisan::output());

        $this->assertSame(0, Artisan::call('faturacao:agt-reenviar', ['submissao' => $submissao->id]));
        $this->assertSame(AgtSubmissao::PENDENTE, $submissao->fresh()->estado);
        $this->assertSame(1, app(AgtSubmissaoService::class)->enviarPendentes()['enviados']);
    }

    public function test_comando_exige_confirmacao_para_payload_divergente_e_recusa_o_que_nao_se_reenvia(): void
    {
        $submissao = $this->submissaoComPayloadDivergente();

        // Sem confirmação (modo não interactivo): nada muda.
        $this->assertSame(1, Artisan::call('faturacao:agt-reenviar', ['submissao' => $submissao->id, '--no-interaction' => true]));
        $this->assertSame(AgtSubmissao::AGUARDA_INTERVENCAO, $submissao->fresh()->estado);

        $this->assertSame(0, Artisan::call('faturacao:agt-reenviar', ['submissao' => $submissao->id, '--confirmo-ausencia-na-agt' => true]));
        $this->assertSame(AgtSubmissao::PENDENTE, $submissao->fresh()->estado);
        $this->assertNull($submissao->fresh()->submission_uuid);

        // Já pendente: o serviço recusa e o comando devolve erro.
        $this->assertSame(1, Artisan::call('faturacao:agt-reenviar', ['submissao' => $submissao->id, '--confirmo-ausencia-na-agt' => true]));
        $this->assertStringContainsString('Só se pode reenviar', Artisan::output());

        $this->assertSame(1, Artisan::call('faturacao:agt-reenviar', ['submissao' => 99999]));
    }

    public function test_so_o_estado_valido_conta_como_confirmacao_fiscal(): void
    {
        $this->assertFalse((new AgtSubmissao(['estado' => AgtSubmissao::ENVIADO]))->confirmadoFiscalmente());
        $this->assertTrue((new AgtSubmissao(['estado' => AgtSubmissao::VALIDO]))->confirmadoFiscalmente());
        $this->assertSame('A aguardar intervenção', (new AgtSubmissao(['estado' => AgtSubmissao::AGUARDA_INTERVENCAO]))->rotulo());
    }

    public function test_request_id_partilhado_por_uuids_diferentes_bloqueia_reconciliacao_do_lote(): void
    {
        $primeira = $this->emitirFatura();
        $segunda = $this->emitirFatura();
        $submissoes = AgtSubmissao::query()->orderBy('id')->get();

        $this->assertCount(2, $submissoes);

        $requestId = '202500000010689';
        $submissoes[0]->update([
            'estado' => AgtSubmissao::ENVIADO,
            'request_id' => $requestId,
            'submission_uuid' => (string) Str::uuid(),
            'ultima_consulta_em' => null,
        ]);
        $submissoes[1]->update([
            'estado' => AgtSubmissao::ENVIADO,
            'request_id' => $requestId,
            'submission_uuid' => (string) Str::uuid(),
            'ultima_consulta_em' => null,
        ]);

        $this->respostaEstado = [
            'resultCode' => '0',
            'documentStatusList' => [
                ['documentNo' => $primeira->numero_documento, 'documentStatus' => 'V'],
                ['documentNo' => $segunda->numero_documento, 'documentStatus' => 'V'],
            ],
        ];

        $resultado = app(AgtSubmissaoService::class)->consultarEstados();

        $this->assertSame(2, $resultado['erros']);
        foreach ($submissoes as $submissao) {
            $atual = $submissao->fresh();
            $this->assertSame(AgtSubmissao::AGUARDA_INTERVENCAO, $atual->estado);
            $this->assertSame('IDENTIDADE_PEDIDO_DIVERGENTE', $atual->erros[0]['codigo']);
            $this->assertSame($requestId, $atual->request_id);
            $this->assertFalse($atual->confirmadoFiscalmente());
        }
        $this->assertSame(0, collect(Http::recorded())->filter(fn ($par) => str_contains($par[0]->url(), 'registarFactura'))->count());
    }

    public function test_consulta_agt_nao_confirma_documento_com_identidade_local_divergente(): void
    {
        $this->emitirFatura();
        $servico = app(AgtSubmissaoService::class);
        $servico->enviarPendentes();

        $submissao = AgtSubmissao::query()->firstOrFail();
        $requestIdOriginal = $submissao->request_id;
        $numeroOriginal = $submissao->documento_no;

        // Simula inconsistência de dados após o aceite da AGT.
        $submissao->update(['documento_no' => 'FT-IDENTIDADE-ALTERADA']);
        $this->respostaEstado = [
            'resultCode' => '0',
            'documentStatusList' => [['documentNo' => $numeroOriginal, 'documentStatus' => 'V']],
        ];

        $resultado = $servico->consultarEstados();

        $submissao->refresh();
        $this->assertSame(1, $resultado['erros']);
        $this->assertSame(AgtSubmissao::AGUARDA_INTERVENCAO, $submissao->estado);
        $this->assertSame('IDENTIDADE_DOCUMENTAL_DIVERGENTE', $submissao->erros[0]['codigo']);
        $this->assertSame($requestIdOriginal, $submissao->request_id);
        $this->assertFalse($submissao->confirmadoFiscalmente());
        $this->assertSame(1, collect(Http::recorded())->filter(fn ($par) => str_contains($par[0]->url(), 'registarFactura'))->count());
    }

    public function test_submissao_com_numero_documental_divergente_nao_e_enviada(): void
    {
        $this->emitirFatura();
        $submissao = AgtSubmissao::query()->firstOrFail();
        $submissao->update(['documento_no' => 'FT-NUMERO-ALTERADO']);

        $resultado = app(AgtSubmissaoService::class)->enviarPendentes();

        $this->assertSame(1, $resultado['erros']);
        $this->assertSame(AgtSubmissao::ERRO, $submissao->fresh()->estado);
        $this->assertSame('LOCAL', $submissao->fresh()->erros[0]['codigo']);
        $this->assertSame(0, collect(Http::recorded())->filter(fn ($par) => str_contains($par[0]->url(), 'registarFactura'))->count());
    }

    public function test_submissao_com_empresa_diferente_da_do_documento_nao_e_enviada(): void
    {
        $this->emitirFatura();
        $submissao = AgtSubmissao::query()->firstOrFail();
        $outraEmpresa = Empresa::create(['nome_comercial' => 'Outra Empresa', 'nif' => '5001636864']);
        $submissao->update(['empresa_id' => $outraEmpresa->id]);

        $resultado = app(AgtSubmissaoService::class)->enviarPendentes($outraEmpresa->id);

        $this->assertSame(1, $resultado['erros']);
        $this->assertSame(AgtSubmissao::ERRO, $submissao->fresh()->estado);
        $this->assertSame('LOCAL', $submissao->fresh()->erros[0]['codigo']);
        $this->assertSame(0, collect(Http::recorded())->filter(fn ($par) => str_contains($par[0]->url(), 'registarFactura'))->count());
    }

    public function test_numero_json_de_decimal_remove_zeros_a_direita(): void
    {
        $this->assertSame('250', NumeroJson::deDecimal('250.00')->literal);
        $this->assertSame('0.5', NumeroJson::deDecimal('0.500')->literal);
        $this->assertSame('14', NumeroJson::deDecimal('14.00')->literal);
        $this->assertSame('0', NumeroJson::deDecimal('0.000')->literal);
        $this->assertSame('1.25', NumeroJson::deDecimal('1.250')->literal);
    }

    public function test_rg_parciais_bloqueiam_arredondamento_que_excederia_iva_total_da_factura(): void
    {
        $this->solicitarSerieReconciliada('FT');
        $this->solicitarSerieReconciliada('RG');

        $faturas = app(FaturaService::class);
        $fatura = $faturas->emitir($faturas->criarRascunho($this->empresa, $this->cliente, [
            ['descricao' => 'Serviço de valor reduzido', 'quantidade' => 1, 'preco_unitario' => '1.00', 'taxa_iva' => 14, 'tax_point_date' => now()->toDateString()],
        ]));

        $recibos = app(ReciboService::class);

        // Cada cêntimo recebido arredonda o IVA proporcional por excesso a 1 cêntimo.
        // O 15.º pagamento não pode criar mais IVA do que os 14 cêntimos da factura.
        for ($i = 0; $i < 14; $i++) {
            $recibos->emitirRegularizacao(
                $this->empresa->id,
                $this->cliente->id,
                '0.01',
                'transferencia',
                $fatura->id,
            );
        }

        try {
            $recibos->emitirRegularizacao(
                $this->empresa->id,
                $this->cliente->id,
                '0.01',
                'transferencia',
                $fatura->id,
            );
            $this->fail('O arredondamento não pode ultrapassar o IVA total da factura.');
        } catch (\DomainException $exception) {
            $this->assertStringContainsString('saldo bruto ou o saldo de IVA', $exception->getMessage());
        }

        $this->assertSame(
            14,
            Recibo::withoutGlobalScopes()
                ->where('empresa_id', $this->empresa->id)
                ->where('fatura_id', $fatura->id)
                ->where('tipo_documento', 'RG')
                ->count(),
        );
    }
}
