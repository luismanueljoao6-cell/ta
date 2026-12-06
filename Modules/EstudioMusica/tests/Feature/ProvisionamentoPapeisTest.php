<?php

namespace Modules\EstudioMusica\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\Core\Models\User;
use Modules\Core\Services\RegistoEmpresaService;
use Modules\EstudioMusica\Support\PapeisEstudio;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ProvisionamentoPapeisTest extends TestCase
{
    use RefreshDatabase;

    protected function registar(string $nif, string $email, array $servicos): User
    {
        return app(RegistoEmpresaService::class)->registar(
            ['nome_comercial' => 'Empresa '.$nif, 'nif' => $nif],
            ['name' => 'Admin '.$nif, 'email' => $email, 'password' => 'Senha-segura-123'],
            $servicos,
        );
    }

    protected function pode(User $utilizador, string $permissao): bool
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($utilizador->empresa_id);
        $registrar->forgetCachedPermissions();
        $utilizador->unsetRelation('roles')->unsetRelation('permissions');

        return $utilizador->can($permissao);
    }

    public function test_cada_empresa_nova_com_estudio_recebe_os_seus_papeis_com_permissoes(): void
    {
        $adminA = $this->registar('510000001', 'a@example.test', ['estudio']);
        $adminB = $this->registar('510000002', 'b@example.test', ['estudio']);

        $this->assertTrue($this->pode($adminA, 'estudiomusica.gerir-salas'));
        $this->assertTrue($this->pode($adminB, 'estudiomusica.gerir-salas'));
        $this->assertTrue($this->pode($adminA, PapeisEstudio::EQUIPA_GERIR));
        $this->assertTrue($this->pode($adminA, PapeisEstudio::TERMOS_PUBLICAR));

        foreach ([$adminA, $adminB] as $admin) {
            $this->assertTrue(Role::where(['name' => 'Recepcao', 'empresa_id' => $admin->empresa_id])->exists());
            $this->assertTrue(Role::where(['name' => 'Engenheiro', 'empresa_id' => $admin->empresa_id])->exists());
        }

        $this->assertSame(2, Role::where('name', 'Administrador')->count());
        $this->assertSame(2, Role::where('name', 'Gestor')->count());
    }

    public function test_empresa_sem_estudio_nao_recebe_os_papeis_do_estudio(): void
    {
        $admin = $this->registar('510000003', 'c@example.test', ['atelier']);

        $this->assertFalse(Role::where(['name' => 'Recepcao', 'empresa_id' => $admin->empresa_id])->exists());
        $this->assertFalse($this->pode($admin, 'estudiomusica.gerir-salas'));
    }

    public function test_ativar_o_estudio_mais_tarde_provisiona_os_papeis(): void
    {
        $admin = $this->registar('510000004', 'd@example.test', ['atelier']);

        $this->actingAs($admin)
            ->put(route('core.servicos.atualizar'), ['servicos' => ['atelier', 'estudio']])
            ->assertRedirect();

        $this->assertTrue(Role::where(['name' => 'Recepcao', 'empresa_id' => $admin->empresa_id])->exists());
        $this->assertTrue($this->pode($admin, 'estudiomusica.gerir-salas'));
    }

    public function test_reprovisionamento_preserva_permissoes_personalizadas_dos_papeis(): void
    {
        $admin = $this->registar('510000006', 'f@example.test', ['estudio']);
        $registrar = app(PermissionRegistrar::class);
        $equipaAnterior = $registrar->getPermissionsTeamId();
        $registrar->setPermissionsTeamId($admin->empresa_id);

        try {
            $permissaoAdmin = Permission::firstOrCreate([
                'name' => 'faturacao.permissao-personalizada',
                'guard_name' => 'web',
            ]);
            $permissaoRececao = Permission::firstOrCreate([
                'name' => 'atelier.permissao-personalizada',
                'guard_name' => 'web',
            ]);

            $papelAdmin = Role::where([
                'name' => 'Administrador',
                'empresa_id' => $admin->empresa_id,
            ])->firstOrFail();
            $papelRececao = Role::where([
                'name' => PapeisEstudio::RECECAO,
                'empresa_id' => $admin->empresa_id,
            ])->firstOrFail();

            $papelAdmin->givePermissionTo($permissaoAdmin);
            $papelRececao->givePermissionTo($permissaoRececao);

            PapeisEstudio::provisionar((int) $admin->empresa_id);

            $this->assertSame((int) $admin->empresa_id, (int) $registrar->getPermissionsTeamId());
            $this->assertTrue($papelAdmin->fresh()->hasPermissionTo($permissaoAdmin));
            $this->assertTrue($papelRececao->fresh()->hasPermissionTo($permissaoRececao));
            $this->assertTrue($papelAdmin->fresh()->hasPermissionTo('estudiomusica.gerir-salas'));
        } finally {
            $registrar->setPermissionsTeamId($equipaAnterior);
        }
    }

    public function test_administrador_atribui_rececao_e_so_o_administrador_pode(): void
    {
        $admin = $this->registar('510000005', 'e@example.test', ['estudio']);

        $colega = User::create([
            'empresa_id' => $admin->empresa_id,
            'name' => 'Colega',
            'email' => 'colega@example.test',
            'password' => Hash::make('Senha-segura-123'),
        ]);

        $this->actingAs($admin)
            ->post(route('estudiomusica.equipa.atribuir'), ['utilizador_id' => $colega->id, 'papel' => 'Recepcao'])
            ->assertRedirect();

        $this->assertTrue($this->pode($colega, 'estudiomusica.gerir-sessoes'));
        $this->assertFalse($this->pode($colega, 'estudiomusica.gerir-salas'));
        $this->assertFalse($this->pode($colega, PapeisEstudio::EQUIPA_GERIR));
        $this->assertFalse($this->pode($colega, PapeisEstudio::TERMOS_PUBLICAR));

        $this->actingAs($colega)->get(route('estudiomusica.equipa.index'))->assertForbidden();
        $this->actingAs($colega)->get(route('estudiomusica.termos.index'))->assertForbidden();
        $this->actingAs($colega)->post(route('estudiomusica.termos.publicar'), [
            'titulo' => 'Termos não autorizados',
            'conteudo' => str_repeat('Cláusula. ', 20),
        ])->assertForbidden();

        $this->actingAs($colega)
            ->post(route('estudiomusica.equipa.atribuir'), ['utilizador_id' => $admin->id, 'papel' => 'Engenheiro'])
            ->assertForbidden();
    }

    public function test_equipa_e_termos_exigem_permissoes_explicitas_e_nao_apenas_o_papel(): void
    {
        $this->withoutVite();
        $admin = $this->registar('510000006', 'f@example.test', ['estudio']);

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($admin->empresa_id);

        $papel = Role::where([
            'name' => 'Administrador',
            'empresa_id' => $admin->empresa_id,
        ])->firstOrFail();

        $papel->revokePermissionTo(PapeisEstudio::EQUIPA_GERIR);
        $papel->revokePermissionTo(PapeisEstudio::TERMOS_PUBLICAR);
        $registrar->forgetCachedPermissions();
        $admin->unsetRelation('roles')->unsetRelation('permissions');

        $colega = User::create([
            'empresa_id' => $admin->empresa_id,
            'name' => 'Colega',
            'email' => 'colega-permissoes@example.test',
            'password' => Hash::make('Senha-segura-123'),
        ]);

        $this->actingAs($admin)->get(route('estudiomusica.equipa.index'))->assertForbidden();
        $this->actingAs($admin)->post(route('estudiomusica.equipa.atribuir'), [
            'utilizador_id' => $colega->id,
            'papel' => 'Recepcao',
        ])->assertForbidden();
        $this->actingAs($admin)->post(route('estudiomusica.equipa.remover'), [
            'utilizador_id' => $colega->id,
            'papel' => 'Recepcao',
        ])->assertForbidden();
        $this->actingAs($admin)->get(route('estudiomusica.termos.index'))->assertForbidden();
        $this->actingAs($admin)->post(route('estudiomusica.termos.publicar'), [
            'titulo' => 'Termos atualizados',
            'conteudo' => str_repeat('Cláusula. ', 20),
        ])->assertForbidden();

        // Reutiliza o provisionador idempotente existente; não cria um segundo fluxo.
        PapeisEstudio::provisionar((int) $admin->empresa_id);
        $admin->unsetRelation('roles')->unsetRelation('permissions');

        $this->actingAs($admin)->get(route('estudiomusica.equipa.index'))->assertOk();
        $this->actingAs($admin)->get(route('estudiomusica.termos.index'))->assertOk();
        $this->actingAs($admin)->post(route('estudiomusica.termos.publicar'), [
            'titulo' => 'Termos atualizados',
            'conteudo' => str_repeat('Cláusula. ', 20),
        ])->assertSessionHas('sucesso');

        // Um papel personalizado com a permissão pode gerir a equipa sem ganhar acesso geral ao Estúdio.
        $registrar->setPermissionsTeamId((int) $admin->empresa_id);
        $papelGestorEquipa = PapeisEstudio::papel('GestorEquipa', (int) $admin->empresa_id);
        $papelGestorEquipa->givePermissionTo(PapeisEstudio::EQUIPA_GERIR);
        $registrar->forgetCachedPermissions();

        $gestorEquipa = User::create([
            'empresa_id' => $admin->empresa_id,
            'name' => 'Gestor de Equipa',
            'email' => 'gestor-equipa@example.test',
            'password' => Hash::make('Senha-segura-123'),
        ]);
        $gestorEquipa->assignRole($papelGestorEquipa);

        $this->actingAs($gestorEquipa)->get(route('estudiomusica.equipa.index'))->assertOk();
        $this->actingAs($gestorEquipa)->get(route('estudiomusica.termos.index'))->assertForbidden();
        $this->actingAs($gestorEquipa)->get(route('estudiomusica.salas.index'))->assertForbidden();
    }

    public function test_gestor_recebe_supervisao_operacional_sem_capacidades_tecnicas_do_engenheiro(): void
    {
        $admin = $this->registar('510000007', 'gestor-estudio@example.test', ['estudio']);

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId((int) $admin->empresa_id);

        $gestor = Role::query()->where('empresa_id', $admin->empresa_id)->where('name', 'Gestor')->firstOrFail();
        $rececao = Role::query()->where('empresa_id', $admin->empresa_id)->where('name', PapeisEstudio::RECECAO)->firstOrFail();
        $engenheiro = Role::query()->where('empresa_id', $admin->empresa_id)->where('name', PapeisEstudio::ENGENHEIRO)->firstOrFail();

        $this->assertTrue($gestor->hasPermissionTo('estudiomusica.gerir-salas'));
        $this->assertTrue($gestor->hasPermissionTo('estudiomusica.gerir-projetos'));
        $this->assertTrue($gestor->hasPermissionTo('estudiomusica.emitir-cobranca'));
        $this->assertTrue($gestor->hasPermissionTo(PapeisEstudio::EQUIPA_GERIR));
        $this->assertTrue($gestor->hasPermissionTo(PapeisEstudio::TERMOS_PUBLICAR));
        $this->assertFalse($gestor->hasPermissionTo('estudiomusica.upload-audio'));

        $this->assertFalse($rececao->hasPermissionTo(PapeisEstudio::EQUIPA_GERIR));
        $this->assertFalse($engenheiro->hasPermissionTo(PapeisEstudio::EQUIPA_GERIR));
        $this->assertTrue($engenheiro->hasPermissionTo('estudiomusica.upload-audio'));
    }

    public function test_gestor_tem_acesso_http_as_areas_operacionais_aprovadas(): void
    {
        $this->withoutVite();
        $admin = $this->registar('510000008', 'gestor-http-estudio@example.test', ['estudio']);

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId((int) $admin->empresa_id);

        $gestor = User::create([
            'empresa_id' => $admin->empresa_id,
            'name' => 'Gestor HTTP Estúdio',
            'email' => 'gestor-http-estudio-utilizador@example.test',
            'password' => Hash::make('Senha-segura-123'),
            'ativo' => true,
            'email_verified_at' => now(),
        ]);
        $gestor->assignRole(Role::query()
            ->where('empresa_id', $admin->empresa_id)
            ->where('name', 'Gestor')
            ->firstOrFail());

        $this->actingAs($gestor)->get(route('estudiomusica.salas.index'))->assertOk();
        $this->actingAs($gestor)->get(route('estudiomusica.equipa.index'))->assertOk();
        $this->actingAs($gestor)->get(route('estudiomusica.termos.index'))->assertOk();
    }
}
