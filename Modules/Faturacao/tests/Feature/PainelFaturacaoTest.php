<?php

namespace Modules\Faturacao\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Modules\Core\Models\Empresa;
use Modules\Core\Models\User;
use Modules\Core\Support\Servico;
use Modules\Faturacao\Models\Cliente;
use Modules\Faturacao\Models\Fatura;
use Modules\Faturacao\Services\FaturaService;
use Modules\Faturacao\Services\ReciboService;
use Modules\Faturacao\Support\PapeisFaturacao;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PainelFaturacaoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    protected function criarEmpresaComUtilizador(string $nif, string $email): array
    {
        $empresa = Empresa::create(['nome_comercial' => 'Empresa '.$nif, 'nif' => $nif]);
        $empresa->aderirServicos([Servico::Faturacao]);

        $utilizador = User::create([
            'empresa_id' => $empresa->id,
            'name' => $email,
            'email' => $email,
            'password' => 'Senha-Forte-123!',
        ]);

        $registrar = app(PermissionRegistrar::class);
        $equipaAnterior = $registrar->getPermissionsTeamId();
        $registrar->setPermissionsTeamId($empresa->id);

        try {
            $papel = Role::firstOrCreate([
                'name' => 'Utilizador',
                'guard_name' => 'web',
                'empresa_id' => $empresa->id,
            ]);
            $utilizador->assignRole($papel);
        } finally {
            $registrar->setPermissionsTeamId($equipaAnterior);
            $registrar->forgetCachedPermissions();
        }

        PapeisFaturacao::provisionar($empresa->id);

        return [$empresa, $utilizador];
    }

    protected function criarRascunho(Empresa $empresa, string $nomeCliente): void
    {
        $cliente = Cliente::create([
            'empresa_id' => $empresa->id,
            'nome' => $nomeCliente,
            'nif' => null,
        ]);

        app(FaturaService::class)->criarRascunho($empresa, $cliente, [[
            'descricao' => 'Serviço de teste',
            'quantidade' => 1,
            'preco_unitario' => '1000.00',
            'taxa_iva' => 14,
            'tax_point_date' => now()->toDateString(),
        ]]);
    }

    public function test_resumo_mensal_inclui_faturas_e_recibos_emitidos_no_ultimo_dia(): void
    {
        [$empresa, $utilizador] = $this->criarEmpresaComUtilizador('630000103', 'painel-data@example.test');
        $cliente = Cliente::create([
            'empresa_id' => $empresa->id,
            'nome' => 'Cliente Data',
            'nif' => null,
        ]);

        $recurso = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertNotFalse($recurso);
        $this->assertTrue(openssl_pkey_export($recurso, $chavePrivadaPem));

        $caminho = sys_get_temp_dir().'/painel-faturacao-'.uniqid().'.pem';
        file_put_contents($caminho, $chavePrivadaPem);
        config([
            'faturacao.chave_privada_path' => $caminho,
            'faturacao.agt.ativo' => false,
        ]);

        $this->beforeApplicationDestroyed(function () use ($caminho) {
            @unlink($caminho);
        });

        $faturas = app(FaturaService::class);

        foreach (['2026-11-01 08:00:00', '2026-11-30 22:30:00'] as $momento) {
            Carbon::setTestNow($momento);

            $faturas->emitir($faturas->criarRascunho($empresa, $cliente, [[
                'descricao' => 'Serviço de teste',
                'quantidade' => 1,
                'preco_unitario' => '5000.00',
                'taxa_iva' => 14,
                'tax_point_date' => now()->toDateString(),
            ]]));
        }

        $faturaFinal = Fatura::withoutGlobalScopes()
            ->where('empresa_id', $empresa->id)
            ->orderByDesc('id')
            ->firstOrFail();

        Carbon::setTestNow('2026-11-30 22:40:00');
        app(ReciboService::class)->emitir($empresa->id, $cliente->id, '5000.00', 'dinheiro', $faturaFinal->id);

        Carbon::setTestNow('2026-11-30 23:00:00');

        $resposta = $this->actingAs($utilizador)->get(route('faturacao.painel'));

        $resposta->assertOk()
            ->assertViewHas('resumo', function (array $resumo): bool {
                return $resumo['documentos_emitidos_mes'] === 2
                    && (float) $resumo['total_faturado_mes'] === 11400.0
                    && (float) $resumo['recebido_mes'] === 5000.0;
            });
    }

    public function test_painel_mostra_resumo_e_apenas_documentos_da_empresa_autenticada(): void
    {
        [$empresaA, $utilizadorA] = $this->criarEmpresaComUtilizador('630000101', 'painel-a@example.test');
        [$empresaB] = $this->criarEmpresaComUtilizador('630000102', 'painel-b@example.test');

        $this->criarRascunho($empresaA, 'Cliente A 1');
        $this->criarRascunho($empresaA, 'Cliente A 2');
        $this->criarRascunho($empresaB, 'Cliente B');

        $resposta = $this->actingAs($utilizadorA)->get(route('faturacao.painel'));

        $resposta->assertOk()
            ->assertViewHas('resumo', function (array $resumo): bool {
                return $resumo['rascunhos'] === 2
                    && $resumo['documentos_emitidos_mes'] === 0
                    && (float) $resumo['total_faturado_mes'] === 0.0
                    && (float) $resumo['recebido_mes'] === 0.0;
            });

        $resposta->assertSee('Cliente A 1')
            ->assertSee('Cliente A 2')
            ->assertDontSee('Cliente B');
    }
}
