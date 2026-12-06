<?php

namespace Modules\Core\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Modules\Core\Models\Empresa;
use Modules\Core\Models\User;
use Modules\Core\Support\PapeisCore;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ResolverAutorizacaoTest extends TestCase
{
    use RefreshDatabase;

    protected function criarUtilizador(string $nif, string $papel = 'Gestor'): array
    {
        $empresa = Empresa::create([
            'nome_comercial' => 'Empresa '.$nif,
            'nif' => $nif,
        ]);
        $utilizador = User::create([
            'empresa_id' => $empresa->id,
            'name' => 'Utilizador '.$nif,
            'email' => 'u'.$nif.'@teste.test',
            'password' => 'Senha-Forte-123!',
            'ativo' => true,
        ]);

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($empresa->id);
        $papelEmpresa = Role::firstOrCreate([
            'name' => $papel,
            'guard_name' => 'web',
            'empresa_id' => $empresa->id,
        ]);
        $utilizador->assignRole($papelEmpresa);

        return [$empresa, $utilizador, $papelEmpresa];
    }

    protected function permissao(string $nome): Permission
    {
        return Permission::firstOrCreate([
            'name' => $nome,
            'guard_name' => 'web',
        ]);
    }

    public function test_permissao_herdada_de_papel_e_aceite(): void
    {
        [$empresa, $utilizador, $papel] = $this->criarUtilizador('630000001');
        app(PermissionRegistrar::class)->setPermissionsTeamId($empresa->id);
        $papel->givePermissionTo($this->permissao(PapeisCore::UTILIZADORES_VER));

        $this->assertTrue($utilizador->fresh()->can(PapeisCore::UTILIZADORES_VER));
    }

    public function test_permissao_direta_spatie_nao_contorna_o_resolver_do_core(): void
    {
        [$empresa, $utilizador] = $this->criarUtilizador('630000002');
        app(PermissionRegistrar::class)->setPermissionsTeamId($empresa->id);
        $utilizador->givePermissionTo($this->permissao(PapeisCore::UTILIZADORES_VER));

        $this->assertFalse($utilizador->fresh()->can(PapeisCore::UTILIZADORES_VER));
    }

    public function test_concessao_individual_ativa_e_revogada_e_resolvida_pelo_core(): void
    {
        [$empresa, $utilizador] = $this->criarUtilizador('630000007');
        app(PermissionRegistrar::class)->setPermissionsTeamId($empresa->id);
        $permissao = $this->permissao(PapeisCore::UTILIZADORES_VER);

        $concessaoId = DB::table('concessoes_permissoes')->insertGetId([
            'empresa_id' => $empresa->id,
            'utilizador_id' => $utilizador->id,
            'permissao_id' => $permissao->id,
            'concedida_por_id' => $utilizador->id,
            'ativa' => true,
            'concedida_em' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertTrue($utilizador->fresh()->can(PapeisCore::UTILIZADORES_VER));

        DB::table('concessoes_permissoes')->where('id', $concessaoId)->update([
            'ativa' => false,
            'revogada_em' => now(),
            'revogada_por_id' => $utilizador->id,
            'updated_at' => now(),
        ]);

        $this->assertFalse($utilizador->fresh()->can(PapeisCore::UTILIZADORES_VER));
    }

    public function test_base_de_dados_rejeita_concessao_de_outra_empresa(): void
    {
        [$empresaA, $utilizador] = $this->criarUtilizador('630000008');
        $empresaB = Empresa::create([
            'nome_comercial' => 'Empresa B',
            'nif' => '630000009',
        ]);
        app(PermissionRegistrar::class)->setPermissionsTeamId($empresaA->id);
        $permissao = $this->permissao(PapeisCore::UTILIZADORES_VER);

        $this->expectException(QueryException::class);

        DB::table('concessoes_permissoes')->insert([
            'empresa_id' => $empresaB->id,
            'utilizador_id' => $utilizador->id,
            'permissao_id' => $permissao->id,
            'concedida_por_id' => $utilizador->id,
            'ativa' => true,
            'concedida_em' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_permissao_reservada_nao_e_concedida_a_gestor_mesmo_se_herdada(): void
    {
        [$empresa, $utilizador, $papel] = $this->criarUtilizador('630000003');
        app(PermissionRegistrar::class)->setPermissionsTeamId($empresa->id);
        $papel->givePermissionTo($this->permissao(PapeisCore::SERVICOS_GERIR));

        $this->assertFalse($utilizador->fresh()->can(PapeisCore::SERVICOS_GERIR));
    }

    public function test_operador_nao_ultrapassa_o_teto_mesmo_com_permissao_no_papel(): void
    {
        [$empresa, $utilizador, $papel] = $this->criarUtilizador('630000012', 'Operador');
        app(PermissionRegistrar::class)->setPermissionsTeamId($empresa->id);
        $papel->givePermissionTo($this->permissao(PapeisCore::UTILIZADORES_GERIR));

        $this->assertFalse($utilizador->fresh()->can(PapeisCore::UTILIZADORES_GERIR));
    }

    public function test_grant_nao_substitui_permissao_explicita_reservada_do_administrador(): void
    {
        [$empresa, $admin] = $this->criarUtilizador('630000011', 'Administrador');
        app(PermissionRegistrar::class)->setPermissionsTeamId($empresa->id);
        $permissao = $this->permissao(PapeisCore::EMPRESA_GERIR);

        DB::table('concessoes_permissoes')->insert([
            'empresa_id' => $empresa->id,
            'utilizador_id' => $admin->id,
            'permissao_id' => $permissao->id,
            'concedida_por_id' => $admin->id,
            'ativa' => true,
            'concedida_em' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertFalse($admin->fresh()->can(PapeisCore::EMPRESA_GERIR));
    }

    public function test_operador_nao_consulta_lista_geral_mesmo_com_permissao_no_papel(): void
    {
        [$empresa, $utilizador, $papel] = $this->criarUtilizador('630000013', 'Operador');
        app(PermissionRegistrar::class)->setPermissionsTeamId($empresa->id);
        $papel->givePermissionTo($this->permissao(PapeisCore::UTILIZADORES_VER));

        $this->assertFalse($utilizador->fresh()->can(PapeisCore::UTILIZADORES_VER));
    }

    public function test_concessao_individual_nao_abre_lista_geral_ao_operador(): void
    {
        [$empresa, $utilizador] = $this->criarUtilizador('630000014', 'Operador');
        app(PermissionRegistrar::class)->setPermissionsTeamId($empresa->id);
        $permissao = $this->permissao(PapeisCore::UTILIZADORES_VER);

        DB::table('concessoes_permissoes')->insert([
            'empresa_id' => $empresa->id,
            'utilizador_id' => $utilizador->id,
            'permissao_id' => $permissao->id,
            'concedida_por_id' => $utilizador->id,
            'ativa' => true,
            'concedida_em' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertFalse($utilizador->fresh()->can(PapeisCore::UTILIZADORES_VER));
    }

    public function test_capacidade_de_delegar_nao_pode_ser_herdada_por_operador(): void
    {
        [$empresa, $utilizador, $papel] = $this->criarUtilizador('630000010', 'Operador');
        app(PermissionRegistrar::class)->setPermissionsTeamId($empresa->id);
        $papel->givePermissionTo($this->permissao(PapeisCore::UTILIZADORES_PERMISSOES_DELEGAR));

        $this->assertFalse($utilizador->fresh()->can(PapeisCore::UTILIZADORES_PERMISSOES_DELEGAR));
    }

    public function test_permissao_catalogada_falha_sem_contexto_de_empresa(): void
    {
        [$empresa, $utilizador, $papel] = $this->criarUtilizador('630000004');
        app(PermissionRegistrar::class)->setPermissionsTeamId($empresa->id);
        $papel->givePermissionTo($this->permissao(PapeisCore::UTILIZADORES_VER));

        app(PermissionRegistrar::class)->setPermissionsTeamId(null);

        $this->assertFalse($utilizador->fresh()->can(PapeisCore::UTILIZADORES_VER));
    }

    public function test_middleware_permission_usa_o_resolver_central(): void
    {
        [$empresa, $utilizador, $papel] = $this->criarUtilizador('630000005');
        app(PermissionRegistrar::class)->setPermissionsTeamId($empresa->id);
        $papel->givePermissionTo($this->permissao(PapeisCore::UTILIZADORES_VER));

        Route::middleware(['auth', 'tenant', 'permission:core.utilizadores.ver'])
            ->get('/_resolver-autorizacao/middleware', fn () => response('ok'));

        $this->actingAs($utilizador)
            ->get('/_resolver-autorizacao/middleware')
            ->assertOk()
            ->assertSeeText('ok');
    }

    public function test_abilities_nao_catalogadas_continuam_a_ser_resolvidas_pelo_gate(): void
    {
        [, $utilizador] = $this->criarUtilizador('630000006');

        Gate::define('core.test.politica', fn (User $ator): bool => $ator->ativo);

        $this->assertTrue(Gate::forUser($utilizador)->allows('core.test.politica'));
    }
}
