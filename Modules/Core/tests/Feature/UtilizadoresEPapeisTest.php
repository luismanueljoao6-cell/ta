<?php

namespace Modules\Core\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Modules\Core\Contracts\LimitesDaEmpresa;
use Modules\Core\Models\Empresa;
use Modules\Core\Models\User;
use Modules\Core\Support\PapeisCore;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Estes testes passam pela camada HTTP a sério (middlewares, rotas,
 * sessão) — ao contrário dos testes de serviço, que a contornam.
 */
class UtilizadoresEPapeisTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    protected function criarEmpresa(string $nif): Empresa
    {
        return Empresa::create(['nome_comercial' => 'Empresa '.$nif, 'nif' => $nif]);
    }

    protected function criarUtilizador(Empresa $empresa, ?string $papel = 'Administrador', bool $ativo = true): User
    {
        $utilizador = User::create([
            'empresa_id' => $empresa->id,
            'name' => 'Utilizador Teste',
            'email' => uniqid('u').'@teste.ao',
            'password' => 'Senha-Forte-123!',
            'ativo' => $ativo,
        ]);

        if ($papel) {
            app(PermissionRegistrar::class)->setPermissionsTeamId($empresa->id);
            $utilizador->assignRole(Role::firstOrCreate([
                'name' => $papel,
                'guard_name' => 'web',
                'empresa_id' => $empresa->id,
            ]));
            if ($papel === 'Administrador') {
                PapeisCore::provisionar($empresa->id);
            }
        }

        return $utilizador;
    }

    protected function definirLimiteUtilizadores(?int $limite): void
    {
        $this->app->bind(LimitesDaEmpresa::class, fn () => new class($limite) implements LimitesDaEmpresa
        {
            public function __construct(protected ?int $limite) {}

            public function limite(Empresa $empresa, string $chave): ?int
            {
                return $chave === 'max_utilizadores' ? $this->limite : null;
            }
        });
    }

    protected function dadosNovoUtilizador(): array
    {
        return [
            'name' => 'Novo Colega',
            'email' => 'novo@teste.ao',
        ];
    }

    public function test_utilizador_ativo_acede_ao_painel(): void
    {
        $utilizador = $this->criarUtilizador($this->criarEmpresa('500000001'));

        $this->actingAs($utilizador)->get('/painel')->assertOk();
    }

    public function test_utilizador_desativado_perde_o_acesso_imediatamente(): void
    {
        $utilizador = $this->criarUtilizador($this->criarEmpresa('500000002'), 'Utilizador', ativo: false);

        $this->actingAs($utilizador)
            ->get('/painel')
            ->assertRedirect(route('core.login'));

        $this->assertGuest();
    }

    public function test_limite_de_utilizadores_do_plano_e_respeitado(): void
    {
        $admin = $this->criarUtilizador($this->criarEmpresa('500000003'));
        $this->definirLimiteUtilizadores(1); // o próprio admin já ocupa a única vaga

        $this->actingAs($admin)
            ->post(route('core.utilizadores.store'), $this->dadosNovoUtilizador())
            ->assertSessionHas('erro');

        $this->assertDatabaseMissing('convites', ['email' => 'novo@teste.ao']);
    }

    public function test_sem_limite_o_convite_e_emitido(): void
    {
        Notification::fake();

        $admin = $this->criarUtilizador($this->criarEmpresa('500000004'));
        $this->definirLimiteUtilizadores(null);

        $this->actingAs($admin)
            ->post(route('core.utilizadores.store'), $this->dadosNovoUtilizador())
            ->assertSessionHas('sucesso');

        // O utilizador só nasce quando o convite é aceite.
        $this->assertDatabaseHas('convites', ['email' => 'novo@teste.ao', 'empresa_id' => $admin->empresa_id]);
        $this->assertDatabaseMissing('users', ['email' => 'novo@teste.ao']);
    }

    public function test_operador_nao_acede_a_listagem_geral_de_utilizadores(): void
    {
        $empresa = $this->criarEmpresa('500000017');
        $operador = $this->criarUtilizador($empresa, 'Operador');
        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($empresa->id);
        $permissao = Permission::firstOrCreate([
            'name' => PapeisCore::UTILIZADORES_VER,
            'guard_name' => 'web',
        ]);
        Role::query()->where('empresa_id', $empresa->id)->where('name', 'Operador')->firstOrFail()->givePermissionTo($permissao);

        $this->actingAs($operador)
            ->get(route('core.utilizadores.index'))
            ->assertForbidden();
    }

    public function test_utilizador_sem_papel_de_administrador_nao_cria_utilizadores(): void
    {
        $normal = $this->criarUtilizador($this->criarEmpresa('500000005'), 'Utilizador');

        $this->actingAs($normal)
            ->post(route('core.utilizadores.store'), $this->dadosNovoUtilizador())
            ->assertForbidden();
    }

    public function test_administrador_nao_desativa_utilizador_de_outra_empresa(): void
    {
        $adminA = $this->criarUtilizador($this->criarEmpresa('500000006'));
        $alvoB = $this->criarUtilizador($this->criarEmpresa('500000007'), 'Utilizador');

        $this->actingAs($adminA)
            ->post(route('core.utilizadores.alternar-ativo', $alvoB))
            ->assertForbidden();

        $this->assertTrue((bool) $alvoB->fresh()->ativo);
    }

    public function test_repetir_pedido_de_desativacao_nao_reativa_o_utilizador(): void
    {
        $empresa = $this->criarEmpresa('500000008');
        $admin = $this->criarUtilizador($empresa);
        $alvo = $this->criarUtilizador($empresa, 'Utilizador');
        $this->definirLimiteUtilizadores(null);
        $dados = ['ativo' => '0'];

        $this->actingAs($admin)
            ->post(route('core.utilizadores.alternar-ativo', $alvo), $dados)
            ->assertSessionHas('sucesso');

        $this->post(route('core.utilizadores.alternar-ativo', $alvo), $dados)
            ->assertSessionHas('sucesso');

        $this->assertFalse((bool) $alvo->fresh()->ativo);
    }

    public function test_repetir_pedido_de_reativacao_permanece_ativo(): void
    {
        $empresa = $this->criarEmpresa('500000009');
        $admin = $this->criarUtilizador($empresa);
        $alvo = $this->criarUtilizador($empresa, 'Utilizador', ativo: false);
        $this->definirLimiteUtilizadores(null);
        $dados = ['ativo' => '1'];

        $this->actingAs($admin)
            ->post(route('core.utilizadores.alternar-ativo', $alvo), $dados)
            ->assertSessionHas('sucesso');

        $this->post(route('core.utilizadores.alternar-ativo', $alvo), $dados)
            ->assertSessionHas('sucesso');

        $this->assertTrue((bool) $alvo->fresh()->ativo);
        $this->assertDatabaseHas('activity_log', [
            'description' => 'utilizador.estado.alterado',
            'subject_type' => User::class,
            'subject_id' => $alvo->id,
        ]);
    }

    public function test_administrador_repoe_2fa_de_utilizador_da_mesma_empresa_e_revoga_tokens(): void
    {
        $empresa = $this->criarEmpresa('500000011');
        $admin = $this->criarUtilizador($empresa);
        $alvo = $this->criarUtilizador($empresa, 'Utilizador');
        $alvo->forceFill([
            'two_factor_secret' => 'JBSWY3DPEHPK3PXP',
            'two_factor_recovery_codes' => ['hash-antigo'],
            'two_factor_confirmed_at' => now(),
            'two_factor_ultimo_passo' => 123,
        ])->save();
        $token = $alvo->createToken('dispositivo');

        $this->actingAs($admin)
            ->post(route('core.utilizadores.repor-2fa', $alvo), ['password' => 'Senha-Forte-123!'])
            ->assertSessionHas('sucesso');

        $atual = $alvo->fresh();
        $this->assertNull($atual->two_factor_secret);
        $this->assertNull($atual->two_factor_recovery_codes);
        $this->assertNull($atual->two_factor_confirmed_at);
        $this->assertNull($atual->two_factor_ultimo_passo);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->accessToken->id]);
        $this->assertDatabaseHas('activity_log', [
            'description' => 'utilizador.2fa.reposto',
            'subject_type' => User::class,
            'subject_id' => $alvo->id,
        ]);
    }

    public function test_reposicao_administrativa_2fa_revoga_todas_as_sessoes_web_do_alvo(): void
    {
        config(['session.driver' => 'database']);

        $empresa = $this->criarEmpresa('500000018');
        $admin = $this->criarUtilizador($empresa);
        $alvo = $this->criarUtilizador($empresa, 'Utilizador');
        $outro = $this->criarUtilizador($this->criarEmpresa('500000019'), 'Utilizador');

        $guardarSessao = function (string $id, User $utilizador): void {
            DB::table('sessions')->insert([
                'id' => $id,
                'user_id' => $utilizador->id,
                'ip_address' => '192.0.2.10',
                'user_agent' => 'Teste de revogação administrativa',
                'payload' => '{}',
                'last_activity' => now()->timestamp,
            ]);
        };

        $guardarSessao('sessao-alvo-atual', $alvo);
        $guardarSessao('sessao-alvo-remota', $alvo);
        $guardarSessao('sessao-outro-utilizador', $outro);

        $this->actingAs($admin)
            ->post(route('core.utilizadores.repor-2fa', $alvo), ['password' => 'Senha-Forte-123!'])
            ->assertSessionHas('sucesso')
            ->assertSessionHas('sucesso', fn (string $mensagem): bool => str_contains($mensagem, 'Foram terminadas 2 sessão(ões) web.'));

        $this->assertDatabaseMissing('sessions', ['id' => 'sessao-alvo-atual']);
        $this->assertDatabaseMissing('sessions', ['id' => 'sessao-alvo-remota']);
        $this->assertDatabaseHas('sessions', ['id' => 'sessao-outro-utilizador']);
        $this->assertDatabaseHas('activity_log', [
            'description' => 'utilizador.2fa.reposto',
            'subject_type' => User::class,
            'subject_id' => $alvo->id,
        ]);
    }

    public function test_administrador_nao_pode_repor_2fa_da_propria_conta(): void
    {
        $empresa = $this->criarEmpresa('500000016');
        $admin = $this->criarUtilizador($empresa);
        $admin->forceFill([
            'two_factor_secret' => 'JBSWY3DPEHPK3PXP',
            'two_factor_confirmed_at' => now(),
        ])->save();

        $this->actingAs($admin)
            ->post(route('core.utilizadores.repor-2fa', $admin), ['password' => 'Senha-Forte-123!'])
            ->assertForbidden();

        $this->assertTrue($admin->fresh()->temDoisFatoresAtivos());
    }

    public function test_reposicao_administrativa_2fa_exige_palavra_passe_correta(): void
    {
        $empresa = $this->criarEmpresa('500000012');
        $admin = $this->criarUtilizador($empresa);
        $alvo = $this->criarUtilizador($empresa, 'Utilizador');
        $alvo->forceFill([
            'two_factor_secret' => 'JBSWY3DPEHPK3PXP',
            'two_factor_confirmed_at' => now(),
        ])->save();

        $this->actingAs($admin)
            ->post(route('core.utilizadores.repor-2fa', $alvo), ['password' => 'incorreta'])
            ->assertSessionHasErrors('password');

        $this->assertTrue($alvo->fresh()->temDoisFatoresAtivos());
    }

    public function test_administrador_nao_pode_repor_2fa_de_outra_empresa(): void
    {
        $admin = $this->criarUtilizador($this->criarEmpresa('500000013'));
        $alvo = $this->criarUtilizador($this->criarEmpresa('500000014'), 'Utilizador');
        $alvo->forceFill([
            'two_factor_secret' => 'JBSWY3DPEHPK3PXP',
            'two_factor_confirmed_at' => now(),
        ])->save();

        $this->actingAs($admin)
            ->post(route('core.utilizadores.repor-2fa', $alvo), ['password' => 'Senha-Forte-123!'])
            ->assertForbidden();

        $this->assertTrue($alvo->fresh()->temDoisFatoresAtivos());
    }

    public function test_utilizador_sem_permissao_nao_pode_repor_2fa(): void
    {
        $empresa = $this->criarEmpresa('500000015');
        $normal = $this->criarUtilizador($empresa, 'Utilizador');
        $alvo = $this->criarUtilizador($empresa, 'Utilizador');
        $alvo->forceFill([
            'two_factor_secret' => 'JBSWY3DPEHPK3PXP',
            'two_factor_confirmed_at' => now(),
        ])->save();

        $this->actingAs($normal)
            ->post(route('core.utilizadores.repor-2fa', $alvo), ['password' => 'Senha-Forte-123!'])
            ->assertForbidden();

        $this->assertTrue($alvo->fresh()->temDoisFatoresAtivos());
    }

    public function test_reativacao_respeita_o_limite_de_utilizadores_ativos(): void
    {
        $empresa = $this->criarEmpresa('500000010');
        $admin = $this->criarUtilizador($empresa);
        $alvo = $this->criarUtilizador($empresa, 'Utilizador', ativo: false);
        $this->definirLimiteUtilizadores(1);

        $this->actingAs($admin)
            ->post(route('core.utilizadores.alternar-ativo', $alvo), ['ativo' => '1'])
            ->assertSessionHas('erro');

        $this->assertFalse((bool) $alvo->fresh()->ativo);
    }

    public function test_falha_ao_revogar_sessoes_aborta_a_reposicao_2fa_com_mensagem_controlada(): void
    {
        $empresa = $this->criarEmpresa('500000020');
        $admin = $this->criarUtilizador($empresa);
        $alvo = $this->criarUtilizador($empresa, 'Utilizador');
        $alvo->forceFill([
            'two_factor_secret' => 'JBSWY3DPEHPK3PXP',
            'two_factor_recovery_codes' => ['hash-antigo'],
            'two_factor_confirmed_at' => now(),
            'two_factor_ultimo_passo' => 123,
        ])->save();

        $servico = \\Mockery::mock(\\Modules\\Core\\Services\\SessaoDispositivoService::class);
        $servico->shouldReceive('revogarTodas')
            ->once()
            ->andThrow(new \\RuntimeException('Falha simulada na ligação de sessões.'));
        $this->app->instance(\\Modules\\Core\\Services\\SessaoDispositivoService::class, $servico);

        $this->actingAs($admin)
            ->post(route('core.utilizadores.repor-2fa', $alvo), ['password' => 'Senha-Forte-123!'])
            ->assertSessionHas('erro');

        $this->assertTrue($alvo->fresh()->temDoisFatoresAtivos());
        $this->assertSame(['hash-antigo'], $alvo->fresh()->two_factor_recovery_codes);
    }
}
