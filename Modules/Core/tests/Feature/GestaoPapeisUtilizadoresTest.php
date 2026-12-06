<?php

namespace Modules\Core\Tests\Feature;

use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Empresa;
use Modules\Core\Models\User;
use Modules\Core\Services\ServicoGestaoPapeis;
use Modules\Core\Support\PapeisCore;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class GestaoPapeisUtilizadoresTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    private function criarEmpresa(string $nif): Empresa
    {
        $empresa = Empresa::create([
            'nome_comercial' => 'Empresa '.$nif,
            'nif' => $nif,
        ]);

        PapeisCore::provisionar((int) $empresa->id);

        return $empresa;
    }

    private function criarUtilizador(Empresa $empresa, string $papel, bool $ativo = true): User
    {
        $utilizador = User::create([
            'empresa_id' => $empresa->id,
            'name' => 'Utilizador '.$papel,
            'email' => strtolower($papel).'-'.uniqid().'@teste.ao',
            'password' => 'Senha-Forte-123!',
            'ativo' => $ativo,
        ]);

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId((int) $empresa->id);

        $role = Role::firstOrCreate([
            'name' => $papel,
            'guard_name' => 'web',
            'empresa_id' => $empresa->id,
        ]);

        $utilizador->assignRole($role);

        return $utilizador;
    }

    public function test_administrador_altera_papel_global_sem_remover_papeis_especializados(): void
    {
        $empresa = $this->criarEmpresa('650000001');
        $admin = $this->criarUtilizador($empresa, 'Administrador');
        $alvo = $this->criarUtilizador($empresa, 'Utilizador');
        $especializado = $this->criarUtilizador($empresa, 'Costureira');

        app(ServicoGestaoPapeis::class)->alterar($admin, $alvo, 'Gestor');
        app(ServicoGestaoPapeis::class)->alterar($admin, $especializado, 'Operador');

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId((int) $empresa->id);

        $this->assertTrue($alvo->fresh()->hasRole('Gestor'));
        $this->assertTrue($especializado->fresh()->hasRole('Operador'));
        $this->assertTrue($especializado->fresh()->hasRole('Costureira'));
        $this->assertDatabaseHas('activity_log', [
            'description' => 'utilizador.papel.alterado',
            'subject_type' => User::class,
            'subject_id' => $alvo->id,
        ]);
    }

    public function test_gestor_pode_alterar_apenas_papeis_de_utilizadores_operacionais(): void
    {
        $empresa = $this->criarEmpresa('650000002');
        $gestor = $this->criarUtilizador($empresa, 'Gestor');
        $operador = $this->criarUtilizador($empresa, 'Utilizador');

        app(ServicoGestaoPapeis::class)->alterar($gestor, $operador, 'Operador');

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId((int) $empresa->id);
        $this->assertTrue($operador->fresh()->hasRole('Operador'));
    }

    public function test_gestor_nao_pode_promover_para_gestor_ou_administrador(): void
    {
        $empresa = $this->criarEmpresa('650000003');
        $gestor = $this->criarUtilizador($empresa, 'Gestor');
        $alvo = $this->criarUtilizador($empresa, 'Operador');

        foreach (['Gestor', 'Administrador'] as $papel) {
            try {
                app(ServicoGestaoPapeis::class)->alterar($gestor, $alvo, $papel);
                self::fail('O Gestor não pode promover utilizadores para '.$papel.'.');
            } catch (DomainException) {
                $this->assertFalse($alvo->fresh()->hasRole($papel));
            }
        }
    }

    public function test_nao_e_possivel_alterar_o_proprio_papel(): void
    {
        $empresa = $this->criarEmpresa('650000004');
        $admin = $this->criarUtilizador($empresa, 'Administrador');

        $this->expectException(DomainException::class);

        app(ServicoGestaoPapeis::class)->alterar($admin, $admin, 'Gestor');
    }

    public function test_nao_e_possivel_gerir_conta_privilegiada_como_gestor(): void
    {
        $empresa = $this->criarEmpresa('650000005');
        $gestor = $this->criarUtilizador($empresa, 'Gestor');
        $outroGestor = $this->criarUtilizador($empresa, 'Gestor');

        $this->expectException(DomainException::class);

        app(ServicoGestaoPapeis::class)->alterar($gestor, $outroGestor, 'Operador');
    }

    public function test_alteracao_de_papel_nao_aceita_utilizador_de_outra_empresa(): void
    {
        $empresaA = $this->criarEmpresa('650000006');
        $empresaB = $this->criarEmpresa('650000007');
        $admin = $this->criarUtilizador($empresaA, 'Administrador');
        $alvo = $this->criarUtilizador($empresaB, 'Utilizador');

        $this->expectException(DomainException::class);

        app(ServicoGestaoPapeis::class)->alterar($admin, $alvo, 'Operador');
    }

    public function test_alteracao_remove_papeis_globais_duplicados_sem_apagar_especializados(): void
    {
        $empresa = $this->criarEmpresa('650000012');
        $admin = $this->criarUtilizador($empresa, 'Administrador');
        $alvo = $this->criarUtilizador($empresa, 'Operador');

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId((int) $empresa->id);
        $alvo->assignRole(Role::query()
            ->where('empresa_id', $empresa->id)
            ->where('name', 'Gestor')
            ->firstOrFail());
        $papelEspecializado = Role::firstOrCreate([
            'empresa_id' => $empresa->id,
            'guard_name' => 'web',
            'name' => 'Costureira',
        ]);
        $alvo->assignRole($papelEspecializado);

        app(ServicoGestaoPapeis::class)->alterar($admin, $alvo, 'Gestor');

        $registrar->setPermissionsTeamId((int) $empresa->id);
        $papeis = $alvo->fresh()->getRoleNames()->all();

        $this->assertContains('Gestor', $papeis);
        $this->assertContains('Costureira', $papeis);
        $this->assertNotContains('Operador', $papeis);
    }

    public function test_alteracao_de_papel_e_idempotente_quando_o_papel_ja_e_o_mesmo(): void
    {
        $empresa = $this->criarEmpresa('650000008');
        $admin = $this->criarUtilizador($empresa, 'Administrador');
        $alvo = $this->criarUtilizador($empresa, 'Operador');

        app(ServicoGestaoPapeis::class)->alterar($admin, $alvo, 'Operador');

        $this->assertSame(0, Activity::query()
            ->where('description', 'utilizador.papel.alterado')
            ->where('subject_id', $alvo->id)
            ->count());
    }

    public function test_http_administrador_pode_alterar_papel_e_gestor_nao_pode_promover(): void
    {
        $empresa = $this->criarEmpresa('650000009');
        $admin = $this->criarUtilizador($empresa, 'Administrador');
        $gestor = $this->criarUtilizador($empresa, 'Gestor');
        $alvo = $this->criarUtilizador($empresa, 'Utilizador');

        $this->actingAs($admin)
            ->put(route('core.utilizadores.papel', $alvo), ['papel' => 'Operador'])
            ->assertRedirect()
            ->assertSessionHas('sucesso');

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId((int) $empresa->id);
        $this->assertTrue($alvo->fresh()->hasRole('Operador'));

        $this->actingAs($gestor)
            ->put(route('core.utilizadores.papel', $alvo), ['papel' => 'Gestor'])
            ->assertRedirect()
            ->assertSessionHas('erro');

        $registrar->setPermissionsTeamId((int) $empresa->id);
        $this->assertFalse($alvo->fresh()->hasRole('Gestor'));
    }

    public function test_http_recusa_alteracao_de_papel_entre_empresas(): void
    {
        $admin = $this->criarUtilizador($this->criarEmpresa('650000010'), 'Administrador');
        $alvo = $this->criarUtilizador($this->criarEmpresa('650000011'), 'Utilizador');

        $this->actingAs($admin)
            ->put(route('core.utilizadores.papel', $alvo), ['papel' => 'Operador'])
            ->assertForbidden();

        app(PermissionRegistrar::class)->setPermissionsTeamId((int) $alvo->empresa_id);
        $this->assertTrue($alvo->fresh()->hasRole('Utilizador'));
    }
}
