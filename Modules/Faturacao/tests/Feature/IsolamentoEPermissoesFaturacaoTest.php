<?php

namespace Modules\Faturacao\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Core\Models\Empresa;
use Modules\Core\Models\User;
use Modules\Core\Support\Servico;
use Modules\Faturacao\Jobs\GerarSafTJob;
use Modules\Faturacao\Models\Cliente;
use Modules\Faturacao\Models\Fatura;
use Modules\Faturacao\Models\Produto;
use Modules\Faturacao\Models\Recibo;
use Modules\Faturacao\Services\FaturaService;
use Modules\Faturacao\Support\PapeisFaturacao;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Isolamento entre empresas e papéis restritos na Faturação: o administrador
 * de uma empresa nunca alcança documentos, recibos ou ficheiros SAF-T de outra,
 * e papéis especializados (Costureira, Engenheiro) não entram na Faturação.
 */
class IsolamentoEPermissoesFaturacaoTest extends TestCase
{
    use RefreshDatabase;

    protected Empresa $empresaA;

    protected Empresa $empresaB;

    protected Cliente $clienteA;

    protected User $adminA;

    protected User $adminB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        $recurso = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($recurso, $pem);
        $caminho = sys_get_temp_dir().'/faturacao-teste-'.uniqid().'.pem';
        file_put_contents($caminho, $pem);
        $this->beforeApplicationDestroyed(fn () => @unlink($caminho));

        config(['faturacao.chave_privada_path' => $caminho, 'faturacao.agt.ativo' => false]);

        $this->empresaA = $this->criarEmpresa('Loja A', '5001636863');
        $this->empresaB = $this->criarEmpresa('Loja B', '5001636864');
        $this->clienteA = Cliente::create(['empresa_id' => $this->empresaA->id, 'nome' => 'Cliente A', 'nif' => null]);
        $this->adminA = $this->criarUtilizador($this->empresaA, 'admin@a.ao', 'Administrador');
        $this->adminB = $this->criarUtilizador($this->empresaB, 'admin@b.ao', 'Administrador');
    }

    protected function criarEmpresa(string $nome, string $nif): Empresa
    {
        $empresa = Empresa::create(['nome_comercial' => $nome, 'nif' => $nif]);
        $empresa->aderirServicos([Servico::Faturacao]);

        return $empresa;
    }

    protected function criarUtilizador(Empresa $empresa, string $email, ?string $papel): User
    {
        $utilizador = User::create(['empresa_id' => $empresa->id, 'name' => $email, 'email' => $email, 'password' => 'Senha-Forte-123!']);

        if ($papel !== null) {
            $registrar = app(PermissionRegistrar::class);
            $registrar->setPermissionsTeamId($empresa->id);
            $utilizador->assignRole(Role::firstOrCreate(['name' => $papel, 'guard_name' => 'web', 'empresa_id' => $empresa->id]));
            $registrar->setPermissionsTeamId(null);
            $registrar->forgetCachedPermissions();
            PapeisFaturacao::provisionar($empresa->id);
        }

        return $utilizador;
    }

    protected function rascunhoDaEmpresaA(): Fatura
    {
        return app(FaturaService::class)->criarRascunho($this->empresaA, $this->clienteA, [
            ['descricao' => 'Serviço', 'quantidade' => 1, 'preco_unitario' => '1000.00', 'taxa_iva' => 14, 'tax_point_date' => now()->toDateString()],
        ]);
    }

    public function test_administrador_de_outra_empresa_nao_alcanca_a_fatura(): void
    {
        $fatura = $this->rascunhoDaEmpresaA();

        $this->actingAs($this->adminB)->get(route('faturacao.faturas.mostrar', $fatura->id))->assertNotFound();
        $this->actingAs($this->adminB)->get(route('faturacao.faturas.editar', $fatura->id))->assertNotFound();
        $this->actingAs($this->adminB)->delete(route('faturacao.faturas.eliminar', $fatura->id))->assertNotFound();
        $this->actingAs($this->adminB)->post(route('faturacao.faturas.emitir', $fatura->id))->assertNotFound();

        $fatura->refresh();
        $this->assertSame('rascunho', $fatura->estado);
    }

    public function test_nao_se_cria_fatura_com_cliente_de_outra_empresa(): void
    {
        $this->actingAs($this->adminB)
            ->post(route('faturacao.faturas.guardar'), [
                'cliente_id' => $this->clienteA->id,
                'linhas' => [['descricao' => 'X', 'quantidade' => 1, 'preco_unitario' => '10.00', 'taxa_iva' => 14]],
            ])
            ->assertSessionHasErrors(['cliente_id']);

        $this->assertSame(0, Fatura::withoutGlobalScopes()->where('empresa_id', $this->empresaB->id)->count());
    }

    public function test_recibo_de_outra_empresa_nao_e_visivel_nem_se_regista_sobre_fatura_alheia(): void
    {
        $faturas = app(FaturaService::class);
        $fatura = $faturas->emitir($this->rascunhoDaEmpresaA());

        $this->actingAs($this->adminA)
            ->post(route('faturacao.recibos.guardar'), ['fatura_id' => $fatura->id, 'chave_idempotencia' => (string) Str::uuid(), 'valor' => '100.00', 'meio_pagamento' => 'transferencia'])
            ->assertSessionHasNoErrors();

        $recibo = Recibo::withoutGlobalScopes()->firstOrFail();

        $this->actingAs($this->adminB)->get(route('faturacao.recibos.mostrar', $recibo->id))->assertNotFound();

        $this->actingAs($this->adminB)
            ->post(route('faturacao.recibos.guardar'), ['fatura_id' => $fatura->id, 'chave_idempotencia' => (string) Str::uuid(), 'valor' => '100.00', 'meio_pagamento' => 'transferencia'])
            ->assertSessionHasErrors(['fatura_id']);

        $this->assertSame(1, Recibo::withoutGlobalScopes()->count());
    }

    public function test_ficheiro_saft_de_outra_empresa_nao_se_descarrega(): void
    {
        Storage::fake('local');
        $nome = 'SAFT_2026-01-01_2026-01-31.xml';
        Storage::disk('local')->put("faturacao/saft/{$this->empresaA->id}/{$nome}", '<AuditFile/>');
        $base = pathinfo($nome, PATHINFO_FILENAME);
        Storage::disk('local')->put(
            "faturacao/saft/{$this->empresaA->id}/meta/{$base}.json",
            json_encode([
                'estado' => GerarSafTJob::ESTADO_VALIDADO,
                'xsd_referencia_1_01_01_verificada' => true,
            ], JSON_THROW_ON_ERROR),
        );

        $this->actingAs($this->adminB)->get(route('faturacao.saft.descarregar', $nome))->assertNotFound();
        $this->actingAs($this->adminA)->get(route('faturacao.saft.descarregar', $nome))->assertOk();
    }

    public function test_papeis_restritos_nao_entram_na_faturacao_mas_os_restantes_sim(): void
    {
        $costureira = $this->criarUtilizador($this->empresaA, 'costureira@a.ao', 'Costureira');
        $engenheiro = $this->criarUtilizador($this->empresaA, 'engenheiro@a.ao', 'Engenheiro');
        $operador = $this->criarUtilizador($this->empresaA, 'operador@a.ao', 'Operador');
        $gestorComPapelRestrito = $this->criarUtilizador($this->empresaA, 'gestor-costureira@a.ao', 'Gestor');
        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($this->empresaA->id);
        $gestorComPapelRestrito->assignRole(Role::firstOrCreate(['name' => 'Costureira', 'guard_name' => 'web', 'empresa_id' => $this->empresaA->id]));
        $this->assertFalse(PapeisFaturacao::podeAceder($gestorComPapelRestrito->fresh()));
        $registrar->setPermissionsTeamId(null);
        $registrar->forgetCachedPermissions();

        $this->actingAs($costureira)->get(route('faturacao.clientes.index'))->assertForbidden();
        $this->actingAs($costureira)->get(route('faturacao.faturas.index'))->assertForbidden();
        $this->actingAs($engenheiro)->get(route('faturacao.recibos.index'))->assertForbidden();
        $this->actingAs($gestorComPapelRestrito)->get(route('faturacao.clientes.index'))->assertForbidden();

        $this->actingAs($operador)->get(route('faturacao.clientes.index'))->assertOk();
        $this->actingAs($this->adminA)->get(route('faturacao.clientes.index'))->assertOk();
    }

    public function test_administrador_com_papel_restrito_mantem_o_acesso(): void
    {
        $misto = $this->criarUtilizador($this->empresaA, 'misto@a.ao', 'Administrador');
        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($this->empresaA->id);
        $misto->assignRole(Role::firstOrCreate(['name' => 'Costureira', 'guard_name' => 'web', 'empresa_id' => $this->empresaA->id]));
        $this->assertTrue(PapeisFaturacao::podeAceder($misto->fresh()));
        $registrar->setPermissionsTeamId(null);
        $registrar->forgetCachedPermissions();

        $this->actingAs($misto)->get(route('faturacao.clientes.index'))->assertOk();
    }

    public function test_utilizador_comum_acede_as_areas_correntes_mas_nao_as_operacoes_de_administrador(): void
    {
        $utilizador = $this->criarUtilizador($this->empresaA, 'utilizador@a.ao', 'Utilizador');

        foreach ([
            'faturacao.clientes.index',
            'faturacao.produtos.index',
            'faturacao.faturas.index',
            'faturacao.orcamentos.index',
        ] as $rota) {
            $this->actingAs($utilizador)->get(route($rota))->assertOk();
        }

        foreach ([
            'faturacao.fornecedores.index',
            'faturacao.compras.index',
            'faturacao.stock.index',
            'faturacao.recibos.criar',
            'faturacao.saft.criar',
        ] as $rota) {
            $this->actingAs($utilizador)->get(route($rota))->assertForbidden();
        }
    }

    public function test_conta_corrente_nao_resolve_cliente_de_outra_empresa(): void
    {
        $this->actingAs($this->adminB)
            ->get(route('faturacao.clientes.conta-corrente', $this->clienteA->id))
            ->assertNotFound();
    }

    public function test_utilizador_comum_nao_executa_mutacoes_reservadas_a_administrador(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);

        $utilizador = $this->criarUtilizador($this->empresaA, 'comum-mutacoes@a.ao', 'Utilizador');
        $fatura = $this->rascunhoDaEmpresaA();

        $pedidos = [
            fn () => $this->post(route('faturacao.faturas.emitir', $fatura->id)),
            fn () => $this->post(route('faturacao.faturas.anular', $fatura->id)),
            fn () => $this->post(route('faturacao.faturas.corrigir', $fatura->id)),
            fn () => $this->post(route('faturacao.recibos.guardar'), [
                'fatura_id' => $fatura->id,
                'valor' => '100.00',
                'meio_pagamento' => 'transferencia',
            ]),
            fn () => $this->post(route('faturacao.fornecedores.store'), []),
            fn () => $this->post(route('faturacao.compras.guardar'), []),
            fn () => $this->post(route('faturacao.stock.store'), []),
            fn () => $this->post(route('faturacao.saft.despachar'), []),
        ];

        foreach ($pedidos as $pedido) {
            $this->actingAs($utilizador);
            $pedido()->assertForbidden();
        }

        $this->assertSame('rascunho', $fatura->fresh()->estado);
        $this->assertSame(0, Recibo::withoutGlobalScopes()->count());
    }

    public function test_permissoes_explicitas_sao_provisionadas_por_empresa_sem_conceder_operacoes_fiscais_a_operadores(): void
    {
        $operador = $this->criarUtilizador($this->empresaA, 'operador-permissoes@a.ao', 'Operador');
        $costureira = $this->criarUtilizador($this->empresaA, 'costureira-permissoes@a.ao', 'Costureira');

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($this->empresaA->id);

        $this->assertTrue($this->adminA->can(PapeisFaturacao::ACESSO));
        $this->assertTrue($this->adminA->can(PapeisFaturacao::FISCAL_GERIR));
        $this->assertTrue($operador->can(PapeisFaturacao::ACESSO));
        $this->assertFalse($operador->can(PapeisFaturacao::FISCAL_GERIR));
        $this->assertFalse($costureira->can(PapeisFaturacao::ACESSO));

        $registrar->setPermissionsTeamId($this->empresaB->id);
        $this->assertTrue($this->adminB->can(PapeisFaturacao::FISCAL_GERIR));
        $this->assertFalse($operador->can(PapeisFaturacao::FISCAL_GERIR));

        $registrar->setPermissionsTeamId(null);
        $registrar->forgetCachedPermissions();
    }

    public function test_utilizador_sem_papel_nao_recebe_acesso_automatico_a_faturacao(): void
    {
        $semPapel = $this->criarUtilizador($this->empresaA, 'sem-papel@a.ao', null);

        $this->actingAs($semPapel)
            ->get(route('faturacao.clientes.index'))
            ->assertForbidden();
    }

    public function test_provisionamento_e_aditivo_e_idempotente(): void
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($this->empresaA->id);

        $administrador = Role::query()
            ->where('name', 'Administrador')
            ->where('empresa_id', $this->empresaA->id)
            ->firstOrFail();
        $personalizada = Permission::firstOrCreate([
            'name' => 'faturacao.personalizada',
            'guard_name' => 'web',
        ]);
        $administrador->givePermissionTo($personalizada);

        $registrar->setPermissionsTeamId(null);
        PapeisFaturacao::provisionar($this->empresaA->id);
        PapeisFaturacao::provisionar($this->empresaA->id);

        $registrar->setPermissionsTeamId($this->empresaA->id);
        $this->assertTrue($administrador->fresh()->hasPermissionTo('faturacao.personalizada'));
        $this->assertTrue($administrador->fresh()->hasPermissionTo(PapeisFaturacao::FISCAL_GERIR));

        $registrar->setPermissionsTeamId(null);
        $registrar->forgetCachedPermissions();
    }

    public function test_papel_criado_depois_do_provisionamento_recebe_apenas_acesso_base(): void
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($this->empresaA->id);

        $secretaria = Role::create([
            'name' => 'Secretária',
            'guard_name' => 'web',
            'empresa_id' => $this->empresaA->id,
        ]);

        $this->assertTrue($secretaria->fresh()->hasPermissionTo(PapeisFaturacao::ACESSO));
        $this->assertTrue($secretaria->fresh()->hasPermissionTo(PapeisFaturacao::DOCUMENTOS_VER));
        $this->assertTrue($secretaria->fresh()->hasPermissionTo(PapeisFaturacao::CATALOGO_GERIR));
        $this->assertTrue($secretaria->fresh()->hasPermissionTo(PapeisFaturacao::ORCAMENTOS_SUPERVISIONAR));
        $this->assertFalse($secretaria->fresh()->hasPermissionTo(PapeisFaturacao::DOCUMENTOS_EMITIR));
        $this->assertFalse($secretaria->fresh()->hasPermissionTo(PapeisFaturacao::FISCAL_GERIR));

        $registrar->setPermissionsTeamId(null);
        $registrar->forgetCachedPermissions();
    }

    public function test_matriz_operacional_provisiona_gestor_e_operador_sem_privilegios_fiscais(): void
    {
        $gestor = $this->criarUtilizador($this->empresaA, 'gestor-matriz@a.ao', 'Gestor');
        $operador = $this->criarUtilizador($this->empresaA, 'operador-matriz@a.ao', 'Operador');

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($this->empresaA->id);

        foreach (PapeisFaturacao::PERMISSOES_GESTOR as $permissao) {
            $this->assertTrue($gestor->fresh()->can($permissao), "Gestor devia receber {$permissao}.");
        }

        foreach (PapeisFaturacao::PERMISSOES_OPERADOR as $permissao) {
            $this->assertTrue($operador->fresh()->can($permissao), "Operador devia receber {$permissao}.");
        }

        foreach ([
            PapeisFaturacao::DOCUMENTOS_VER,
            PapeisFaturacao::DOCUMENTOS_EMITIR,
            PapeisFaturacao::CATALOGO_GERIR,
            PapeisFaturacao::ORCAMENTOS_SUPERVISIONAR,
            PapeisFaturacao::COMPRAS_GERIR,
            PapeisFaturacao::STOCK_GERIR,
            PapeisFaturacao::FISCAL_GERIR,
        ] as $permissao) {
            $this->assertFalse($operador->fresh()->can($permissao), "Operador não devia receber {$permissao}.");
        }

        $this->assertTrue($gestor->fresh()->can(PapeisFaturacao::DOCUMENTOS_EMITIR));
        $this->assertFalse($gestor->fresh()->can(PapeisFaturacao::FISCAL_GERIR));

        $registrar->setPermissionsTeamId(null);
        $registrar->forgetCachedPermissions();
    }

    public function test_operador_prepara_compras_mas_nao_ve_documentos_emitidos_nem_gera_catalogo(): void
    {
        $operador = $this->criarUtilizador($this->empresaA, 'operador-limites@a.ao', 'Operador');
        $rascunho = $this->rascunhoDaEmpresaA();
        $emitida = app(FaturaService::class)->emitir($this->rascunhoDaEmpresaA());
        $this->actingAs($this->adminA)->post(route('faturacao.recibos.guardar'), [
            'fatura_id' => $emitida->id,
            'chave_idempotencia' => (string) Str::uuid(),
            'valor' => '100.00',
            'meio_pagamento' => 'transferencia',
        ])->assertSessionHasNoErrors();
        $recibo = Recibo::withoutGlobalScopes()->firstOrFail();

        $this->actingAs($operador)->get(route('faturacao.painel'))
            ->assertOk()
            ->assertDontSee($emitida->numero_documento)
            ->assertDontSee($recibo->numero_documento)
            ->assertDontSee('Total faturado este mês');

        $this->actingAs($operador)->get(route('faturacao.faturas.index'))
            ->assertOk()
            ->assertDontSee($emitida->numero_documento);
        $this->get(route('faturacao.faturas.mostrar', $rascunho->id))->assertOk();
        $this->get(route('faturacao.faturas.mostrar', $emitida->id))->assertNotFound();

        foreach ([
            'faturacao.fornecedores.index',
            'faturacao.compras.index',
            'faturacao.compras.criar',
            'faturacao.stock.index',
            'faturacao.faturas.criar',
            'faturacao.orcamentos.criar',
        ] as $rota) {
            $this->get(route($rota))->assertOk();
        }

        $this->post(route('faturacao.faturas.guardar'), [])->assertSessionHasErrors();
        $this->post(route('faturacao.orcamentos.guardar'), [])->assertSessionHasErrors();
        $this->post(route('faturacao.compras.guardar'), [])->assertSessionHasErrors();

        $pedidosProibidos = [
            'listar recibos' => fn () => $this->get(route('faturacao.recibos.index')),
            'consultar conta corrente' => fn () => $this->get(route('faturacao.clientes.conta-corrente', $this->clienteA->id)),
            'listar notas fiscais' => fn () => $this->get(route('faturacao.notas.index')),
            'aceder ao SAF-T' => fn () => $this->get(route('faturacao.saft.criar')),
            'emitir fatura' => fn () => $this->post(route('faturacao.faturas.emitir', $rascunho->id)),
            'criar recibo' => fn () => $this->post(route('faturacao.recibos.guardar'), []),
            'criar fornecedor' => fn () => $this->post(route('faturacao.fornecedores.store'), []),
            'criar produto' => fn () => $this->post(route('faturacao.produtos.store'), []),
            'criar categoria' => fn () => $this->post(route('faturacao.produtos.categorias.store'), []),
            'receber compra' => fn () => $this->post(route('faturacao.compras.receber', 999999)),
        ];

        foreach ($pedidosProibidos as $operacao => $pedido) {
            $resposta = $pedido();
            $this->assertSame(403, $resposta->getStatusCode(), "O Operador não devia poder {$operacao}.");
        }

        $this->get(route('faturacao.clientes.index'))
            ->assertOk()
            ->assertDontSee('Conta corrente');
    }

    public function test_gestor_pode_emitir_faturas_e_recibos_mas_nao_executa_operacoes_fiscais_reservadas(): void
    {
        $gestor = $this->criarUtilizador($this->empresaA, 'gestor-emissao@a.ao', 'Gestor');
        $fatura = $this->rascunhoDaEmpresaA();

        $this->actingAs($gestor)
            ->post(route('faturacao.faturas.emitir', $fatura->id))
            ->assertSessionHas('sucesso');

        $emitida = $fatura->fresh();
        $this->get(route('faturacao.recibos.criar', ['fatura' => $emitida->id]))->assertOk();
        $this->get(route('faturacao.fornecedores.index'))->assertOk();
        $this->get(route('faturacao.compras.index'))->assertOk();
        $this->get(route('faturacao.stock.index'))->assertOk();
        $this->get(route('faturacao.recibos.index'))->assertOk();
        $this->get(route('faturacao.clientes.conta-corrente', $this->clienteA->id))->assertOk();
        $this->get(route('faturacao.clientes.index'))->assertOk()->assertSee('Conta corrente');

        $this->get(route('faturacao.notas.index'))->assertForbidden();
        $this->get(route('faturacao.saft.criar'))->assertForbidden();
        $this->post(route('faturacao.faturas.anular', $emitida->id))->assertForbidden();
        $this->post(route('faturacao.faturas.corrigir', $emitida->id))->assertForbidden();
    }

    public function test_operador_regista_entradas_e_saidas_mas_nao_pode_fazer_ajustes_diretos(): void
    {
        $operador = $this->criarUtilizador($this->empresaA, 'operador-stock@a.ao', 'Operador');
        $produto = Produto::create([
            'empresa_id' => $this->empresaA->id,
            'nome' => 'Produto para movimentos',
            'unidade' => 'un',
            'preco_unitario' => '100.00',
            'taxa_iva' => '14',
            'ativo' => true,
            'controla_stock' => true,
            'stock_minimo' => '0.000',
        ]);

        $this->actingAs($operador)
            ->post(route('faturacao.stock.store'), [
                'produto_id' => $produto->id,
                'tipo' => 'entrada',
                'quantidade' => '1.000',
                'motivo' => 'Entrada autorizada',
                'chave_idempotencia' => (string) Str::uuid(),
            ])
            ->assertRedirect(route('faturacao.stock.index'))
            ->assertSessionHasNoErrors();

        $this->actingAs($operador)
            ->post(route('faturacao.stock.store'), [
                'produto_id' => $produto->id,
                'tipo' => 'ajuste',
                'quantidade' => '1.000',
                'motivo' => 'Ajuste não autorizado',
                'chave_idempotencia' => (string) Str::uuid(),
            ])
            ->assertForbidden();
    }
}
