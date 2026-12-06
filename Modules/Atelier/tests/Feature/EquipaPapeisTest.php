<?php

namespace Modules\Atelier\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Atelier\Services\EquipaService;
use Modules\Atelier\Support\PapeisAtelier;
use Modules\Core\Http\Middleware\ExigirServico;
use Modules\Core\Http\Middleware\VerificarSubscricaoAtiva;
use Modules\Core\Models\Empresa;
use Modules\Core\Models\User;
use Modules\Core\Support\Acesso;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class EquipaPapeisTest extends TestCase
{
    use RefreshDatabase;

    public function test_o_mesmo_papel_em_duas_empresas_nao_e_partilhado(): void
    {
        $servico = app(EquipaService::class);
        $papel = config('atelier.papel_costureira');

        $empresaA = Empresa::create(['nome_comercial' => 'Atelier A', 'nif' => '400000201']);
        $empresaB = Empresa::create(['nome_comercial' => 'Atelier B', 'nif' => '400000202']);

        PapeisAtelier::provisionar($empresaA->id);
        PapeisAtelier::provisionar($empresaB->id);

        $userA = User::create(['empresa_id' => $empresaA->id, 'name' => 'Ana', 'email' => 'ana@a.test', 'password' => bcrypt('segredo123')]);
        $userB = User::create(['empresa_id' => $empresaB->id, 'name' => 'Bia', 'email' => 'bia@b.test', 'password' => bcrypt('segredo123')]);

        app(PermissionRegistrar::class)->setPermissionsTeamId($empresaA->id);
        $servico->atribuirPapel($userA, $papel);

        app(PermissionRegistrar::class)->setPermissionsTeamId($empresaB->id);
        $servico->atribuirPapel($userB, $papel);

        $papeis = Role::where('name', $papel)->get();

        $this->assertCount(2, $papeis, 'Cada empresa deve ter o seu proprio papel.');
        $this->assertCount(2, Role::where('name', 'Gestor')->get());
        $this->assertCount(2, Role::where('name', 'Operador')->get());
        $this->assertEqualsCanonicalizing(
            [$empresaA->id, $empresaB->id],
            $papeis->pluck('empresa_id')->all()
        );
    }

    public function test_permissoes_sao_aditivas_especificas_por_papel_e_isoladas_por_empresa(): void
    {
        $empresaA = Empresa::create(['nome_comercial' => 'Atelier Permissões A', 'nif' => '400000203']);
        $empresaB = Empresa::create(['nome_comercial' => 'Atelier Permissões B', 'nif' => '400000204']);

        PapeisAtelier::provisionar($empresaA->id);
        PapeisAtelier::provisionar($empresaB->id);

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($empresaA->id);

        $personalizada = Permission::firstOrCreate([
            'name' => 'atelier.personalizada',
            'guard_name' => 'web',
        ]);
        $papelAdmin = Role::where('name', 'Administrador')->where('empresa_id', $empresaA->id)->firstOrFail();
        $papelAdmin->givePermissionTo($personalizada);

        // Uma nova sincronização não pode apagar permissões que já existiam.
        PapeisAtelier::provisionar($empresaA->id);
        $registrar->setPermissionsTeamId($empresaA->id);
        $registrar->forgetCachedPermissions();
        $this->assertTrue($papelAdmin->fresh()->hasPermissionTo($personalizada));

        $admin = User::create(['empresa_id' => $empresaA->id, 'name' => 'Admin', 'email' => 'admin-permissoes@a.test', 'password' => bcrypt('segredo123'), 'ativo' => true]);
        $secretaria = User::create(['empresa_id' => $empresaA->id, 'name' => 'Secretária', 'email' => 'secretaria@a.test', 'password' => bcrypt('segredo123'), 'ativo' => true]);
        $costureira = User::create(['empresa_id' => $empresaA->id, 'name' => 'Costureira', 'email' => 'costureira@a.test', 'password' => bcrypt('segredo123'), 'ativo' => true]);

        $admin->assignRole($papelAdmin);
        $secretaria->assignRole(Role::where('name', 'Secretária')->where('empresa_id', $empresaA->id)->firstOrFail());
        $costureira->assignRole(Role::where('name', 'Costureira')->where('empresa_id', $empresaA->id)->firstOrFail());

        $this->assertTrue(Acesso::pode($admin, 'atelier.equipa.gerir'));
        $this->assertTrue(Acesso::pode($secretaria, 'atelier.pedidos.financeiro'));
        $this->assertFalse(Acesso::pode($secretaria, 'atelier.equipa.gerir'));
        $this->assertTrue(Acesso::pode($costureira, 'atelier.pedidos.estado'));
        $this->assertFalse(Acesso::pode($costureira, 'atelier.pedidos.financeiro'));

        $registrar->setPermissionsTeamId($empresaB->id);
        $this->assertFalse(Acesso::pode($admin, 'atelier.equipa.gerir'));

        $gestor = User::create(['empresa_id' => $empresaA->id, 'name' => 'Gestor A', 'email' => 'gestor-isolamento@a.test', 'password' => bcrypt('segredo123'), 'ativo' => true]);
        $registrar->setPermissionsTeamId($empresaA->id);
        $gestor->assignRole(Role::where('name', 'Gestor')->where('empresa_id', $empresaA->id)->firstOrFail());
        $this->assertTrue(Acesso::pode($gestor, 'atelier.equipa.gerir'));

        $registrar->setPermissionsTeamId($empresaB->id);
        $this->assertFalse(Acesso::pode($gestor, 'atelier.equipa.gerir'), 'O papel Gestor de outra empresa não pode conceder capacidades neste tenant.');
    }

    public function test_matriz_global_de_gestor_e_operador_e_provisionada_sem_elevar_especialistas(): void
    {
        $empresa = Empresa::create(['nome_comercial' => 'Atelier Matriz', 'nif' => '400000205']);
        PapeisAtelier::provisionar((int) $empresa->id);

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId((int) $empresa->id);

        $gestor = Role::query()->where('empresa_id', $empresa->id)->where('name', 'Gestor')->firstOrFail();
        $operador = Role::query()->where('empresa_id', $empresa->id)->where('name', 'Operador')->firstOrFail();
        $costureira = Role::query()->where('empresa_id', $empresa->id)->where('name', config('atelier.papel_costureira'))->firstOrFail();

        $this->assertTrue($gestor->hasPermissionTo('atelier.crm.gerir'));
        $this->assertTrue($gestor->hasPermissionTo('atelier.equipa.gerir'));
        $this->assertTrue($gestor->hasPermissionTo('atelier.campanhas.gerir'));
        $this->assertFalse($gestor->hasPermissionTo('atelier.pedidos.financeiro'));
        $this->assertFalse($gestor->hasPermissionTo('atelier.perfil.gerir'));

        $this->assertTrue($operador->hasPermissionTo('atelier.pedidos.gerir'));
        $this->assertTrue($operador->hasPermissionTo('atelier.crm.gerir'));
        $this->assertFalse($operador->hasPermissionTo('atelier.equipa.gerir'));
        $this->assertFalse($operador->hasPermissionTo('atelier.perfil.gerir'));
        $this->assertFalse($operador->hasPermissionTo('atelier.orcamentos.gerir'));

        $this->assertTrue($costureira->hasPermissionTo('atelier.pedidos.estado'));
        $this->assertFalse($costureira->hasPermissionTo('atelier.crm.gerir'));
        $this->assertFalse($costureira->hasPermissionTo('atelier.equipa.gerir'));
    }

    public function test_gestor_e_operador_respeitam_a_matriz_nas_rotas_http_da_equipa(): void
    {
        $this->withoutVite();
        // O teste isola autorização por capacidade; subscrição e contratação do módulo
        // são pré-condições comerciais testadas pelos respetivos middlewares.
        $this->withoutMiddleware([VerificarSubscricaoAtiva::class, ExigirServico::class]);
        $empresa = Empresa::create(['nome_comercial' => 'Atelier HTTP Matriz', 'nif' => '400000206']);
        PapeisAtelier::provisionar((int) $empresa->id);

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId((int) $empresa->id);

        $gestor = User::create(['empresa_id' => $empresa->id, 'name' => 'Gestor HTTP', 'email' => 'gestor-http@atelier.test', 'password' => bcrypt('segredo123'), 'ativo' => true, 'email_verified_at' => now()]);
        $operador = User::create(['empresa_id' => $empresa->id, 'name' => 'Operador HTTP', 'email' => 'operador-http@atelier.test', 'password' => bcrypt('segredo123'), 'ativo' => true, 'email_verified_at' => now()]);

        $gestor->assignRole(Role::query()->where('empresa_id', $empresa->id)->where('name', 'Gestor')->firstOrFail());
        $operador->assignRole(Role::query()->where('empresa_id', $empresa->id)->where('name', 'Operador')->firstOrFail());

        $this->actingAs($gestor)->get(route('atelier.equipa.index'))->assertOk();
        $this->actingAs($operador)->get(route('atelier.equipa.index'))->assertForbidden();
    }
}
