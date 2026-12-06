<?php

namespace Modules\Core\Tests\Feature;

use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Modules\Core\Contracts\LimitesDaEmpresa;
use Modules\Core\Models\Convite;
use Modules\Core\Models\Empresa;
use Modules\Core\Models\User;
use Modules\Core\Notifications\ConviteDeUtilizador;
use Modules\Core\Services\ConviteService;
use Modules\Core\Services\TenantManager;
use Modules\Core\Support\PapeisCore;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ConvitesAdministracaoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Notification::fake();

        // Estes testes validam autorização; os limites de plano são cobertos
        // separadamente em ConvitesServicoTest.
        $this->app->bind(LimitesDaEmpresa::class, fn () => new class implements LimitesDaEmpresa
        {
            public function limite(Empresa $empresa, string $chave): ?int
            {
                return null;
            }
        });
    }

    protected function criarEmpresa(string $nif): Empresa
    {
        $empresa = Empresa::create(['nome_comercial' => 'Empresa '.$nif, 'nif' => $nif]);
        PapeisCore::provisionar((int) $empresa->id);

        return $empresa;
    }

    protected function criarUtilizador(Empresa $empresa, string $papel = 'Administrador'): User
    {
        $utilizador = User::create([
            'empresa_id' => $empresa->id,
            'name' => 'Utilizador Teste',
            'email' => uniqid('u').'@teste.ao',
            'password' => 'Senha-Forte-123!',
        ]);

        app(PermissionRegistrar::class)->setPermissionsTeamId($empresa->id);
        $utilizador->assignRole(Role::firstOrCreate([
            'name' => $papel,
            'guard_name' => 'web',
            'empresa_id' => $empresa->id,
        ]));
        if ($papel === 'Administrador') {
            PapeisCore::provisionar($empresa->id);
        }

        return $utilizador;
    }

    protected function emitir(
        User $admin,
        string $email,
        bool $administrador = false,
        ?string $papel = null,
    ): Convite {
        return app(ConviteService::class)->convidar($admin, $email, null, $administrador, $papel);
    }

    public function test_administrador_emite_o_convite_sem_criar_utilizador(): void
    {
        $admin = $this->criarUtilizador($this->criarEmpresa('530000001'));

        $this->actingAs($admin)
            ->post(route('core.utilizadores.store'), [
                'name' => 'Novo Colega',
                'email' => 'Novo@Teste.ao',
                'administrador' => 1,
            ])
            ->assertSessionHas('sucesso');

        $this->assertDatabaseHas('convites', [
            'email' => 'novo@teste.ao',
            'empresa_id' => $admin->empresa_id,
            'administrador' => 1,
            'convidado_por' => $admin->id,
        ]);
        $this->assertDatabaseMissing('users', ['email' => 'novo@teste.ao']);
        Notification::assertSentOnDemand(ConviteDeUtilizador::class);
    }

    public function test_email_ja_registado_na_propria_empresa_e_recusado_sem_expor_detalhes(): void
    {
        $admin = $this->criarUtilizador($this->criarEmpresa('530000002'));

        $this->actingAs($admin)
            ->post(route('core.utilizadores.store'), ['email' => $admin->email])
            ->assertSessionHas('erro', ConviteService::MENSAGEM_EMAIL_INDISPONIVEL);

        $this->assertDatabaseCount('convites', 0);
    }

    public function test_nao_revela_se_o_email_pertence_a_outra_empresa_e_ignora_maiusculas(): void
    {
        $empresaA = $this->criarEmpresa('530000015');
        $empresaB = $this->criarEmpresa('530000016');
        $adminA = $this->criarUtilizador($empresaA);
        $adminB = $this->criarUtilizador($empresaB);

        $adminB->forceFill(['email' => 'Conta-Privada@Teste.ao'])->save();

        $this->actingAs($adminA)
            ->post(route('core.utilizadores.store'), ['email' => 'conta-privada@teste.ao'])
            ->assertSessionHas('erro', ConviteService::MENSAGEM_EMAIL_INDISPONIVEL)
            ->assertSessionMissing('errors');

        $this->assertDatabaseMissing('convites', [
            'empresa_id' => $empresaA->id,
            'email' => 'conta-privada@teste.ao',
        ]);
    }

    public function test_administrador_ve_os_convites_pendentes_e_nao_os_revogados(): void
    {
        $admin = $this->criarUtilizador($this->criarEmpresa('530000003'));
        $this->emitir($admin, 'pendente@teste.ao');
        $revogado = $this->emitir($admin, 'revogado@teste.ao');
        app(ConviteService::class)->revogar($admin, $revogado);

        $this->actingAs($admin)
            ->get(route('core.utilizadores.index'))
            ->assertOk()
            ->assertSee('pendente@teste.ao')
            ->assertDontSee('revogado@teste.ao');
    }

    public function test_administrador_revoga_o_convite(): void
    {
        $admin = $this->criarUtilizador($this->criarEmpresa('530000004'));
        $convite = $this->emitir($admin, 'novo@teste.ao');

        $this->actingAs($admin)
            ->post(route('core.convites.revogar', $convite))
            ->assertSessionHas('sucesso');

        $this->assertNotNull(Convite::withoutGlobalScopes()->find($convite->id)->revogado_em);
    }

    public function test_administrador_de_outra_empresa_nao_revoga_o_convite(): void
    {
        $adminA = $this->criarUtilizador($this->criarEmpresa('530000005'));
        $adminB = $this->criarUtilizador($this->criarEmpresa('530000006'));
        $convite = $this->emitir($adminA, 'novo@teste.ao');

        $resposta = $this->actingAs($adminB)->post(route('core.convites.revogar', $convite));

        $this->assertContains($resposta->getStatusCode(), [403, 404]);
        $this->assertNull(Convite::withoutGlobalScopes()->find($convite->id)->revogado_em);
    }

    public function test_utilizador_sem_papel_de_administrador_nao_revoga_nem_convida(): void
    {
        $empresa = $this->criarEmpresa('530000007');
        $admin = $this->criarUtilizador($empresa);
        $normal = $this->criarUtilizador($empresa, 'Utilizador');
        $convite = $this->emitir($admin, 'novo@teste.ao');

        $this->actingAs($normal)
            ->post(route('core.convites.revogar', $convite))
            ->assertForbidden();

        $this->actingAs($normal)
            ->post(route('core.utilizadores.store'), ['email' => 'outro@teste.ao'])
            ->assertForbidden();

        $this->assertNull(Convite::withoutGlobalScopes()->find($convite->id)->revogado_em);
        $this->assertDatabaseMissing('convites', ['email' => 'outro@teste.ao']);
    }

    public function test_gestor_com_permissao_de_convidar_nao_pode_promover_a_administrador(): void
    {
        $empresa = $this->criarEmpresa('530000008');
        $gestor = $this->criarUtilizador($empresa, 'Gestor');

        app(PermissionRegistrar::class)->setPermissionsTeamId($empresa->id);
        $permissao = Permission::firstOrCreate([
            'name' => PapeisCore::UTILIZADORES_CONVIDAR,
            'guard_name' => 'web',
        ]);
        Role::query()
            ->where('name', 'Gestor')
            ->where('empresa_id', $empresa->id)
            ->firstOrFail()
            ->givePermissionTo($permissao);

        $this->actingAs($gestor)
            ->post(route('core.utilizadores.store'), [
                'email' => 'promocao@teste.ao',
                'administrador' => true,
            ])
            ->assertSessionHas('erro');

        $this->assertDatabaseMissing('convites', ['email' => 'promocao@teste.ao']);
    }

    public function test_gestor_com_permissao_de_convidar_pode_convidar_utilizador_operacional(): void
    {
        $empresa = $this->criarEmpresa('530000009');
        $gestor = $this->criarUtilizador($empresa, 'Gestor');

        app(PermissionRegistrar::class)->setPermissionsTeamId($empresa->id);
        $permissao = Permission::firstOrCreate([
            'name' => PapeisCore::UTILIZADORES_CONVIDAR,
            'guard_name' => 'web',
        ]);
        Role::query()
            ->where('name', 'Gestor')
            ->where('empresa_id', $empresa->id)
            ->firstOrFail()
            ->givePermissionTo($permissao);

        $this->actingAs($gestor)
            ->post(route('core.utilizadores.store'), [
                'email' => 'operacional@teste.ao',
                'papel' => 'Operador',
            ])
            ->assertSessionHas('sucesso');

        $this->assertDatabaseHas('convites', [
            'email' => 'operacional@teste.ao',
            'empresa_id' => $empresa->id,
            'administrador' => false,
            'papel' => 'Operador',
        ]);
    }

    public function test_gestor_nao_revoga_convite_de_administrador_ou_gestor(): void
    {
        $empresa = $this->criarEmpresa('530000014');
        $admin = $this->criarUtilizador($empresa);
        $gestor = $this->criarUtilizador($empresa, 'Gestor');
        $conviteAdmin = $this->emitir($admin, 'convite-admin@teste.ao', administrador: true);
        $conviteGestor = app(ConviteService::class)->convidar(
            $admin,
            'convite-gestor@teste.ao',
            'Novo Gestor',
            false,
            'Gestor',
        );

        $this->actingAs($gestor)
            ->post(route('core.convites.revogar', $conviteAdmin))
            ->assertForbidden();

        $this->post(route('core.convites.revogar', $conviteGestor))
            ->assertForbidden();

        $this->assertNull(Convite::withoutGlobalScopes()->find($conviteAdmin->id)->revogado_em);
        $this->assertNull(Convite::withoutGlobalScopes()->find($conviteGestor->id)->revogado_em);
    }

    public function test_administrador_pode_convidar_gestor(): void
    {
        $admin = $this->criarUtilizador($this->criarEmpresa('530000011'));

        $this->actingAs($admin)
            ->post(route('core.utilizadores.store'), [
                'email' => 'novo-gestor@teste.ao',
                'papel' => 'Gestor',
            ])
            ->assertSessionHas('sucesso');

        $this->assertDatabaseHas('convites', [
            'email' => 'novo-gestor@teste.ao',
            'empresa_id' => $admin->empresa_id,
            'administrador' => false,
            'papel' => 'Gestor',
        ]);
    }

    public function test_gestor_nao_pode_promover_outro_gestor_por_http(): void
    {
        $empresa = $this->criarEmpresa('530000012');
        $gestor = $this->criarUtilizador($empresa, 'Gestor');

        app(PermissionRegistrar::class)->setPermissionsTeamId($empresa->id);
        $permissao = Permission::firstOrCreate([
            'name' => PapeisCore::UTILIZADORES_CONVIDAR,
            'guard_name' => 'web',
        ]);
        Role::query()
            ->where('name', 'Gestor')
            ->where('empresa_id', $empresa->id)
            ->firstOrFail()
            ->givePermissionTo($permissao);

        $this->actingAs($gestor)
            ->post(route('core.utilizadores.store'), [
                'email' => 'gestor-indevido@teste.ao',
                'papel' => 'Gestor',
            ])
            ->assertSessionHas('erro');

        $this->assertDatabaseMissing('convites', ['email' => 'gestor-indevido@teste.ao']);
    }

    public function test_aceitar_convite_atribui_o_papel_operacional_guardado(): void
    {
        $empresa = $this->criarEmpresa('530000013');
        $token = Str::random(64);

        app(TenantManager::class)->comEmpresa((int) $empresa->id, function () use ($empresa, $token): void {
            Convite::create([
                'empresa_id' => $empresa->id,
                'email' => 'gestor-aceite@teste.ao',
                'name' => 'Novo Gestor',
                'administrador' => false,
                'papel' => 'Gestor',
                'token_hash' => hash('sha256', $token),
                'expires_at' => now()->addDay(),
            ]);
        });

        $utilizador = app(ConviteService::class)->aceitar($token, 'Novo Gestor', 'Senha-Forte-123!');

        app(PermissionRegistrar::class)->setPermissionsTeamId($empresa->id);
        $this->assertTrue($utilizador->fresh()->hasRole('Gestor'));
        $this->assertFalse($utilizador->fresh()->hasRole('Administrador'));
    }

    public function test_servico_revalida_autorizacao_antes_de_emitir_ou_revogar_convites(): void
    {
        $empresa = $this->criarEmpresa('530000010');
        $admin = $this->criarUtilizador($empresa);
        $normal = $this->criarUtilizador($empresa, 'Utilizador');
        $convite = $this->emitir($admin, 'existente@teste.ao');

        try {
            app(ConviteService::class)->convidar($normal, 'nao-autorizado@teste.ao', null, false);
            self::fail('O serviço deveria recusar a emissão por utilizador sem permissão.');
        } catch (DomainException) {
            $this->assertDatabaseMissing('convites', ['email' => 'nao-autorizado@teste.ao']);
        }

        try {
            app(ConviteService::class)->revogar($normal, $convite);
            self::fail('O serviço deveria recusar a revogação por utilizador sem permissão.');
        } catch (DomainException) {
            $this->assertNull(Convite::withoutGlobalScopes()->find($convite->id)->revogado_em);
        }
    }
}
