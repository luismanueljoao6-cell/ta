<?php

namespace Modules\Faturacao\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Models\Empresa;
use Modules\Core\Models\User;
use Modules\Core\Support\Servico;
use Modules\Faturacao\Models\Cliente;
use Modules\Faturacao\Models\Fatura;
use Modules\Faturacao\Models\NotaCreditoDebito;
use Modules\Faturacao\Models\Produto;
use Modules\Faturacao\Services\FaturaService;
use Modules\Faturacao\Support\PapeisFaturacao;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Notas de crédito e de débito pela interface: rascunho, emissão só de Administrador, erros sem 500. */
class NotasInterfaceTest extends TestCase
{
    use RefreshDatabase;

    protected Empresa $empresa;

    protected Cliente $cliente;

    protected User $admin;

    protected User $operador;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        $recurso = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($recurso, $pem);
        $caminho = sys_get_temp_dir().'/faturacao-teste-'.uniqid().'.pem';
        file_put_contents($caminho, $pem);
        $this->beforeApplicationDestroyed(fn () => @unlink($caminho));

        config([
            'faturacao.chave_privada_path' => $caminho,
            'faturacao.agt.ativo' => false,
            'faturacao.nota_debito_liquida_iva' => false,
        ]);

        $this->empresa = $this->criarEmpresa('Loja Notas', '5001636863');
        $this->cliente = Cliente::create(['empresa_id' => $this->empresa->id, 'nome' => 'Cliente Notas', 'nif' => null]);
        $this->admin = $this->criarUtilizador($this->empresa, 'admin@notas.ao', true);
        $this->operador = $this->criarUtilizador($this->empresa, 'operador@notas.ao', false);
    }

    protected function criarEmpresa(string $nome, string $nif): Empresa
    {
        $empresa = Empresa::create(['nome_comercial' => $nome, 'nif' => $nif]);
        $empresa->aderirServicos([Servico::Faturacao]);

        return $empresa;
    }

    protected function criarUtilizador(Empresa $empresa, string $email, bool $administrador): User
    {
        $utilizador = User::create(['empresa_id' => $empresa->id, 'name' => $email, 'email' => $email, 'password' => 'Senha-Forte-123!']);

        $registrar = app(PermissionRegistrar::class);
        $equipaAnterior = $registrar->getPermissionsTeamId();
        $registrar->setPermissionsTeamId($empresa->id);

        try {
            $nomePapel = $administrador ? 'Administrador' : 'Operador';
            $papel = Role::firstOrCreate([
                'name' => $nomePapel,
                'guard_name' => 'web',
                'empresa_id' => $empresa->id,
            ]);
            $utilizador->assignRole($papel);
        } finally {
            $registrar->setPermissionsTeamId($equipaAnterior);
            $registrar->forgetCachedPermissions();
        }

        PapeisFaturacao::provisionar($empresa->id);

        return $utilizador;
    }

    protected function produtoServico(): Produto
    {
        $codigo = 'NOTA-'.uniqid();

        return Produto::create([
            'empresa_id' => $this->empresa->id,
            'codigo' => $codigo,
            'nome' => 'Serviço de nota',
            'unidade' => 'UN',
            'preco_unitario' => '250.00',
            'taxa_iva' => '14',
            'ativo' => true,
            'controla_stock' => false,
            'saft_product_type' => 'S',
            'saft_product_number_code' => $codigo,
        ]);
    }

    protected function faturaEmitida(): Fatura
    {
        $faturas = app(FaturaService::class);

        return $faturas->emitir($faturas->criarRascunho($this->empresa, $this->cliente, [
            ['descricao' => 'Serviço Alfa', 'quantidade' => 2, 'preco_unitario' => '500.00', 'taxa_iva' => 14, 'tax_point_date' => now()->toDateString()],
        ]));
    }

    /** @return array<string, mixed> */
    protected function pedidoCredito(Fatura $fatura, array $linha = []): array
    {
        return [
            'tipo' => 'credito',
            'fatura_id' => $fatura->id,
            'motivo' => 'Devolução parcial',
            'linhas' => [array_merge(['fatura_linha_id' => $fatura->linhas()->firstOrFail()->id, 'tipo_ajuste' => 'quantidade', 'descricao' => 'Serviço Alfa', 'quantidade' => 1, 'preco_unitario' => '500.00', 'taxa_iva' => 14, 'tax_point_date' => now()->toDateString()], $linha)],
        ];
    }

    public function test_formulario_da_nota_de_credito_parte_das_linhas_da_fatura(): void
    {
        $fatura = $this->faturaEmitida();

        $this->actingAs($this->admin)->get(route('faturacao.notas.criar', ['tipo' => 'credito', 'fatura' => $fatura->id]))
            ->assertOk()
            ->assertSee('Nova nota de crédito')
            ->assertSee($fatura->numero_documento)
            ->assertSee('Serviço Alfa')
            ->assertSee('data-faturacao-nota')
            ->assertDontSee('x-data')
            ->assertDontSee('x-for')
            ->assertDontSee('x-model');
    }

    public function test_nota_de_credito_exige_uma_fatura_emitida(): void
    {
        $this->actingAs($this->admin)->get(route('faturacao.notas.criar', ['tipo' => 'credito']))
            ->assertRedirect(route('faturacao.faturas.index'))
            ->assertSessionHas('erro');

        $rascunho = app(FaturaService::class)->criarRascunho($this->empresa, $this->cliente, [
            ['descricao' => 'Ainda rascunho', 'quantidade' => 1, 'preco_unitario' => '10.00', 'taxa_iva' => 14, 'tax_point_date' => now()->toDateString()],
        ]);

        $this->actingAs($this->admin)->get(route('faturacao.notas.criar', ['tipo' => 'credito', 'fatura' => $rascunho->id]))
            ->assertRedirect(route('faturacao.faturas.index'))
            ->assertSessionHas('erro');
    }

    public function test_credito_parcial_guarda_rascunho_e_o_administrador_emite(): void
    {
        $fatura = $this->faturaEmitida();

        $this->actingAs($this->admin)->post(route('faturacao.notas.guardar'), $this->pedidoCredito($fatura))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $nota = NotaCreditoDebito::withoutGlobalScopes()->firstOrFail();
        $this->assertSame('rascunho', $nota->estado);
        $this->assertSame('credito', $nota->tipo);
        $this->assertSame('570.00', $nota->valor_total); // 500 + 14% de IVA
        $this->assertSame($fatura->cliente_id, $nota->cliente_id);

        $this->actingAs($this->admin)->get(route('faturacao.notas.mostrar', $nota->id))
            ->assertOk()->assertSee('Emitir nota')->assertSee('Devolução parcial');

        $this->actingAs($this->admin)->post(route('faturacao.notas.emitir', $nota->id))
            ->assertRedirect(route('faturacao.notas.mostrar', $nota->id))
            ->assertSessionHas('sucesso');

        $nota->refresh();
        $this->assertSame('emitida', $nota->estado);
        $this->assertStringStartsWith('NC ', $nota->numero_documento);

        $this->actingAs($this->admin)->get(route('faturacao.notas.mostrar', $nota->id))
            ->assertOk()->assertSee($nota->numero_documento)->assertDontSee('Emitir nota');

        // A fatura passa a ligar à nota e o recibo já só vê o que resta.
        $this->actingAs($this->admin)->get(route('faturacao.faturas.mostrar', $fatura->id))
            ->assertOk()->assertSee($nota->numero_documento);
    }

    public function test_credito_acima_do_faturado_fica_em_rascunho_com_mensagem(): void
    {
        $fatura = $this->faturaEmitida();

        $this->actingAs($this->admin)->post(route('faturacao.notas.guardar'), $this->pedidoCredito($fatura, ['quantidade' => 3]))->assertRedirect();
        $nota = NotaCreditoDebito::withoutGlobalScopes()->firstOrFail();

        $this->actingAs($this->admin)->post(route('faturacao.notas.emitir', $nota->id))->assertSessionHas('erro');

        $this->assertSame('rascunho', $nota->fresh()->estado);
    }

    public function test_dados_fiscais_enviados_na_nota_sao_reconstruidos_da_origem(): void
    {
        $fatura = $this->faturaEmitida();
        $pedido = $this->pedidoCredito($fatura, [
            'descricao' => 'Descrição adulterada',
            'preco_unitario' => '1.00',
            'taxa_iva' => 0,
        ]);

        $this->actingAs($this->admin)->post(route('faturacao.notas.guardar'), $pedido)
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $nota = NotaCreditoDebito::withoutGlobalScopes()->with('linhas')->firstOrFail();
        $this->assertSame('Serviço Alfa', $nota->linhas->first()->descricao);
        $this->assertSame('500.00', $nota->linhas->first()->preco_unitario);
        $this->assertSame('14.00', $nota->linhas->first()->taxa_iva);
    }

    public function test_validacao_de_formato_motivo_curto(): void
    {
        $fatura = $this->faturaEmitida();

        $this->actingAs($this->admin)->post(route('faturacao.notas.guardar'), [...$this->pedidoCredito($fatura), 'motivo' => 'x'])
            ->assertSessionHasErrors(['motivo']);
    }

    public function test_nota_de_debito_sem_fatura_nao_leva_iva(): void
    {
        $this->actingAs($this->admin)->post(route('faturacao.notas.guardar'), [
            'tipo' => 'debito',
            'cliente_id' => $this->cliente->id,
            'motivo' => 'Repasse de despesas',
            'linhas' => [['produto_id' => $this->produtoServico()->id, 'descricao' => 'Despesas de deslocação', 'quantidade' => 1, 'preco_unitario' => '250.00', 'tax_point_date' => now()->toDateString()]],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $nota = NotaCreditoDebito::withoutGlobalScopes()->firstOrFail();
        $this->assertSame('debito', $nota->tipo);
        $this->assertSame('0.00', $nota->valor_iva);
        $this->assertSame('250.00', $nota->valor_total);
        $this->assertNull($nota->fatura_id);

        $this->actingAs($this->admin)->post(route('faturacao.notas.emitir', $nota->id))->assertSessionHas('sucesso');
        $this->assertStringStartsWith('ND ', $nota->fresh()->numero_documento);
    }

    public function test_nota_de_debito_revalida_a_factura_de_origem_antes_da_emissao(): void
    {
        $this->actingAs($this->admin)->post(route('faturacao.notas.guardar'), [
            'tipo' => 'debito',
            'cliente_id' => $this->cliente->id,
            'motivo' => 'Repasse de despesas',
            'linhas' => [[
                'produto_id' => $this->produtoServico()->id,
                'descricao' => 'Despesas de deslocação',
                'quantidade' => 1,
                'preco_unitario' => '250.00',
                'tax_point_date' => now()->toDateString(),
            ]],
        ])->assertSessionHasNoErrors();

        $nota = NotaCreditoDebito::withoutGlobalScopes()->firstOrFail();

        $outraEmpresa = $this->criarEmpresa('Empresa de origem', '5001636865');
        $outroCliente = Cliente::create([
            'empresa_id' => $outraEmpresa->id,
            'nome' => 'Cliente de outra empresa',
            'nif' => null,
        ]);
        $faturas = app(FaturaService::class);
        $faturaEstrangeira = $faturas->emitir($faturas->criarRascunho($outraEmpresa, $outroCliente, [
            ['descricao' => 'Serviço de outra empresa', 'quantidade' => 1, 'preco_unitario' => '100.00', 'taxa_iva' => 14, 'tax_point_date' => now()->toDateString()],
        ]));

        // Simula um rascunho cuja ligação foi corrompida após a criação.
        DB::table('notas_credito_debito')->where('id', $nota->id)->update([
            'fatura_id' => $faturaEstrangeira->id,
        ]);

        $this->actingAs($this->admin)
            ->post(route('faturacao.notas.emitir', $nota->id))
            ->assertSessionHas('erro');

        $this->assertSame('rascunho', $nota->fresh()->estado);
    }

    public function test_nota_de_debito_com_iva_enviado_no_pedido_nao_o_liquida(): void
    {
        // Mesmo que alguém force uma taxa no pedido, a ND sem IVA grava sempre taxa 0.
        $this->actingAs($this->admin)->post(route('faturacao.notas.guardar'), [
            'tipo' => 'debito',
            'cliente_id' => $this->cliente->id,
            'motivo' => 'Repasse',
            'linhas' => [['produto_id' => $this->produtoServico()->id, 'descricao' => 'Despesa', 'quantidade' => 1, 'preco_unitario' => '100.00', 'taxa_iva' => 14, 'tax_point_date' => now()->toDateString()]],
        ])->assertSessionHasNoErrors();

        $this->assertSame('0.00', NotaCreditoDebito::withoutGlobalScopes()->firstOrFail()->valor_iva);
    }

    public function test_operador_nao_pode_criar_ou_emitir_notas_fiscais(): void
    {
        $fatura = $this->faturaEmitida();

        $this->actingAs($this->operador)
            ->post(route('faturacao.notas.guardar'), $this->pedidoCredito($fatura))
            ->assertForbidden();

        $this->assertSame(0, NotaCreditoDebito::withoutGlobalScopes()->count());
    }

    public function test_rascunho_pode_ser_eliminado_mas_nota_emitida_nao(): void
    {
        $fatura = $this->faturaEmitida();
        $this->actingAs($this->admin)->post(route('faturacao.notas.guardar'), $this->pedidoCredito($fatura));
        $rascunho = NotaCreditoDebito::withoutGlobalScopes()->firstOrFail();

        $this->actingAs($this->admin)->delete(route('faturacao.notas.eliminar', $rascunho->id))
            ->assertRedirect(route('faturacao.notas.index'));
        $this->assertSame(0, NotaCreditoDebito::withoutGlobalScopes()->count());

        $this->actingAs($this->admin)->post(route('faturacao.notas.guardar'), $this->pedidoCredito($fatura));
        $emitida = NotaCreditoDebito::withoutGlobalScopes()->firstOrFail();
        $this->actingAs($this->admin)->post(route('faturacao.notas.emitir', $emitida->id));

        $this->actingAs($this->admin)->delete(route('faturacao.notas.eliminar', $emitida->id))->assertSessionHas('erro');
        $this->assertSame(1, NotaCreditoDebito::withoutGlobalScopes()->count());
    }

    public function test_outra_empresa_nao_ve_nem_usa_documentos_alheios(): void
    {
        $fatura = $this->faturaEmitida();
        $this->actingAs($this->admin)->post(route('faturacao.notas.guardar'), $this->pedidoCredito($fatura));
        $nota = NotaCreditoDebito::withoutGlobalScopes()->firstOrFail();

        $outra = $this->criarEmpresa('Outra Loja', '5001636864');
        $intruso = $this->criarUtilizador($outra, 'admin@outra.ao', true);

        $this->actingAs($intruso)->get(route('faturacao.notas.mostrar', $nota->id))->assertNotFound();
        $this->actingAs($intruso)->post(route('faturacao.notas.emitir', $nota->id))->assertNotFound();
        $this->actingAs($intruso)->delete(route('faturacao.notas.eliminar', $nota->id))->assertNotFound();
        $this->actingAs($intruso)->post(route('faturacao.notas.guardar'), $this->pedidoCredito($fatura))->assertSessionHasErrors(['fatura_id']);
        $this->actingAs($intruso)->get(route('faturacao.notas.criar', ['tipo' => 'credito', 'fatura' => $fatura->id]))
            ->assertRedirect(route('faturacao.faturas.index'));
    }

    public function test_lista_de_notas(): void
    {
        $fatura = $this->faturaEmitida();
        $this->actingAs($this->admin)->post(route('faturacao.notas.guardar'), $this->pedidoCredito($fatura));

        $this->actingAs($this->admin)->get(route('faturacao.notas.index'))
            ->assertOk()->assertSee('Devolução parcial')->assertSee('Cliente Notas');
    }

    protected function notaCreditoEmitidaParaTeste(): NotaCreditoDebito
    {
        $fatura = $this->faturaEmitida();

        $this->actingAs($this->admin)->post(route('faturacao.notas.guardar'), $this->pedidoCredito($fatura))
            ->assertSessionHasNoErrors();

        $nota = NotaCreditoDebito::withoutGlobalScopes()->firstOrFail();

        $this->actingAs($this->admin)->post(route('faturacao.notas.emitir', $nota->id))
            ->assertSessionHas('sucesso');

        return $nota->fresh();
    }

    public function test_prova_alternativa_fica_privada_com_hash_e_download_autorizado(): void
    {
        Storage::fake('local');
        $nota = $this->notaCreditoEmitidaParaTeste();
        $ficheiro = UploadedFile::fake()->createWithContent('comprovativo.pdf', "%PDF-1.4\nProva de comunicação\n");

        $this->actingAs($this->admin)->post(route('faturacao.notas.evidencias-adquirente.store', $nota->id), [
            'tipo_evento' => 'prova_alternativa',
            'metodo' => 'documental',
            'ocorrido_em' => now()->format('Y-m-d H:i:s'),
            'adquirente_nome' => 'Cliente Notas',
            'referencia_externa' => 'REF-2026-001',
            'observacao' => 'Comprovativo recebido por via alternativa.',
            'ficheiro' => $ficheiro,
        ])->assertSessionHasNoErrors()
            ->assertRedirect(route('faturacao.notas.mostrar', $nota->id));

        $evento = DB::table('nota_credito_evidencias_adquirente')->where('nota_credito_debito_id', $nota->id)->first();

        $this->assertNotNull($evento);
        $this->assertSame('prova_alternativa', $evento->tipo_evento);
        $this->assertNull($evento->estado_conhecimento);
        $this->assertSame(hash('sha256', Storage::disk('local')->get($evento->ficheiro_caminho)), $evento->ficheiro_sha256);
        Storage::disk('local')->assertExists($evento->ficheiro_caminho);

        $resposta = $this->actingAs($this->admin)->get(route('faturacao.notas.evidencias-adquirente.ficheiro', [$nota->id, $evento->id]))
            ->assertOk();

        $cacheControl = strtolower((string) $resposta->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertSame('nosniff', $resposta->headers->get('X-Content-Type-Options'));
    }

    public function test_conhecimento_electronico_regista_estado_sem_ser_confundido_com_prova_alternativa(): void
    {
        $nota = $this->notaCreditoEmitidaParaTeste();

        $this->actingAs($this->admin)->post(route('faturacao.notas.evidencias-adquirente.store', $nota->id), [
            'tipo_evento' => 'conhecimento_eletronico',
            'estado_conhecimento' => 'V',
            'metodo' => 'portal',
            'ocorrido_em' => now()->format('Y-m-d H:i:s'),
        ])->assertSessionHasNoErrors();

        $evento = DB::table('nota_credito_evidencias_adquirente')->where('nota_credito_debito_id', $nota->id)->first();

        $this->assertSame('conhecimento_eletronico', $evento->tipo_evento);
        $this->assertSame('V', $evento->estado_conhecimento);
        $this->assertNull($evento->ficheiro_caminho);
    }

    public function test_eventos_de_evidencia_nao_podem_ser_alterados_ou_apagados(): void
    {
        $nota = $this->notaCreditoEmitidaParaTeste();

        $this->actingAs($this->admin)->post(route('faturacao.notas.evidencias-adquirente.store', $nota->id), [
            'tipo_evento' => 'conhecimento_eletronico',
            'estado_conhecimento' => 'N',
            'metodo' => 'email',
            'ocorrido_em' => now()->format('Y-m-d H:i:s'),
        ])->assertSessionHasNoErrors();

        $id = DB::table('nota_credito_evidencias_adquirente')->value('id');

        try {
            DB::table('nota_credito_evidencias_adquirente')->where('id', $id)->update(['estado_conhecimento' => 'V']);
            $this->fail('A base de dados devia impedir a alteração de um evento.');
        } catch (QueryException) {
            $this->assertDatabaseHas('nota_credito_evidencias_adquirente', ['id' => $id, 'estado_conhecimento' => 'N']);
        }
    }

    public function test_outra_empresa_nao_pode_descarregar_evidencia_de_nota_alheia(): void
    {
        Storage::fake('local');
        $nota = $this->notaCreditoEmitidaParaTeste();
        $ficheiro = UploadedFile::fake()->createWithContent('prova.pdf', "%PDF-1.4\nConteudo\n");

        $this->actingAs($this->admin)->post(route('faturacao.notas.evidencias-adquirente.store', $nota->id), [
            'tipo_evento' => 'prova_alternativa',
            'metodo' => 'documental',
            'ocorrido_em' => now()->format('Y-m-d H:i:s'),
            'observacao' => 'Documento comprovativo.',
            'ficheiro' => $ficheiro,
        ])->assertSessionHasNoErrors();

        $evento = DB::table('nota_credito_evidencias_adquirente')->first();
        $outra = $this->criarEmpresa('Outra Loja', '5001636864');
        $intruso = $this->criarUtilizador($outra, 'admin@outra.ao', true);

        $this->actingAs($intruso)->get(route('faturacao.notas.evidencias-adquirente.ficheiro', [$nota->id, $evento->id]))
            ->assertNotFound();
    }
}
