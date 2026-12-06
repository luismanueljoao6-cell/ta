<?php

namespace Tests\\Feature;

use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Modules\\Armazem\\Support\\PapeisArmazem;
use Modules\\Core\\Models\\Empresa;
use Spatie\\Permission\\Models\\Permission;
use Spatie\\Permission\\Models\\Role;
use Spatie\\Permission\\PermissionRegistrar;
use Tests\\TestCase;

class PapeisArmazemTest extends TestCase
{
    use RefreshDatabase;

    public function test_provisiona_permissoes_para_administrador_de_cada_empresa(): void
    {
        $empresaA = Empresa::create([
            'nome_comercial' => 'Empresa Armazem A',
            'nif' => '630200101',
        ]);
        $empresaB = Empresa::create([
            'nome_comercial' => 'Empresa Armazem B',
            'nif' => '630200102',
        ]);

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId(999);
        PapeisArmazem::provisionar((int) $empresaA->id);
        PapeisArmazem::provisionar((int) $empresaB->id);

        $this->assertSame(999, $registrar->getPermissionsTeamId());

        $registrar->setPermissionsTeamId((int) $empresaA->id);
        $adminA = Role::query()
            ->where('empresa_id', $empresaA->id)
            ->where('name', 'Administrador')
            ->firstOrFail();

        $this->assertEqualsCanonicalizing(
            PapeisArmazem::PERMISSOES,
            $adminA->permissions()->pluck('name')->all(),
        );

        $registrar->setPermissionsTeamId((int) $empresaB->id);
        $adminB = Role::query()
            ->where('empresa_id', $empresaB->id)
            ->where('name', 'Administrador')
            ->firstOrFail();

        $this->assertNotSame($adminA->id, $adminB->id);
        $this->assertEqualsCanonicalizing(
            PapeisArmazem::PERMISSOES,
            $adminB->permissions()->pluck('name')->all(),
        );
    }

    public function test_provisionamento_nao_remove_permissoes_de_outros_modulos(): void
    {
        $empresa = Empresa::create([
            'nome_comercial' => 'Empresa Permissoes Preservadas',
            'nif' => '630200103',
        ]);

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId((int) $empresa->id);

        $permissaoFaturacao = Permission::firstOrCreate([
            'name' => 'faturacao.documentos.ver',
            'guard_name' => 'web',
        ]);
        $administrador = Role::firstOrCreate([
            'name' => 'Administrador',
            'guard_name' => 'web',
            'empresa_id' => $empresa->id,
        ]);
        $administrador->givePermissionTo($permissaoFaturacao);

        PapeisArmazem::provisionar((int) $empresa->id);

        $registrar->setPermissionsTeamId((int) $empresa->id);
        $administrador->refresh();

        $this->assertTrue($administrador->hasPermissionTo($permissaoFaturacao));
        $this->assertTrue($administrador->hasPermissionTo('armazem.inventarios.aprovar'));
        $this->assertTrue($administrador->hasPermissionTo('armazem.inventarios.rejeitar'));
    }

    public function test_provisiona_subconjuntos_operacionais_sem_aprovacao_para_operador(): void
    {
        $empresa = Empresa::create([
            'nome_comercial' => 'Empresa Matriz Armazem',
            'nif' => '630200104',
        ]);

        PapeisArmazem::provisionar((int) $empresa->id);

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId((int) $empresa->id);

        $gestor = Role::query()->where('empresa_id', $empresa->id)->where('name', 'Gestor')->firstOrFail();
        $operador = Role::query()->where('empresa_id', $empresa->id)->where('name', 'Operador')->firstOrFail();

        $this->assertEqualsCanonicalizing(
            PapeisArmazem::PERMISSOES_GESTOR,
            $gestor->permissions()->pluck('name')->all(),
        );
        $this->assertEqualsCanonicalizing(
            PapeisArmazem::PERMISSOES_OPERADOR,
            $operador->permissions()->pluck('name')->all(),
        );

        $this->assertFalse($operador->hasPermissionTo('armazem.inventarios.aprovar'));
        $this->assertFalse($operador->hasPermissionTo('armazem.inventarios.rejeitar'));
        $this->assertFalse($operador->hasPermissionTo('armazem.inventarios.cancelar'));
        $this->assertFalse($operador->hasPermissionTo('armazem.gerir'));
        $this->assertFalse($operador->hasPermissionTo('armazem.stock.minimos.gerir'));

        $this->assertTrue($gestor->hasPermissionTo('armazem.inventarios.aprovar'));
        $this->assertTrue($gestor->hasPermissionTo('armazem.stock.minimos.gerir'));
        $this->assertFalse($gestor->hasPermissionTo('armazem.gerir'));
    }

    public function test_provisionamento_e_aditivo_idempotente_nos_papeis_operacionais(): void
    {
        $empresa = Empresa::create([
            'nome_comercial' => 'Empresa Papeis Idempotentes',
            'nif' => '630200107',
        ]);

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId((int) $empresa->id);

        $permissaoPersonalizada = Permission::firstOrCreate([
            'name' => 'armazem.relatorio.interno.ver',
            'guard_name' => 'web',
        ]);

        PapeisArmazem::provisionar((int) $empresa->id);

        $gestor = Role::query()->where('empresa_id', $empresa->id)->where('name', 'Gestor')->firstOrFail();
        $operador = Role::query()->where('empresa_id', $empresa->id)->where('name', 'Operador')->firstOrFail();

        $gestor->givePermissionTo($permissaoPersonalizada);
        $operador->givePermissionTo($permissaoPersonalizada);

        PapeisArmazem::provisionar((int) $empresa->id);
        $registrar->setPermissionsTeamId((int) $empresa->id);

        $gestor->refresh();
        $operador->refresh();

        $this->assertTrue($gestor->hasPermissionTo($permissaoPersonalizada));
        $this->assertTrue($operador->hasPermissionTo($permissaoPersonalizada));
        $this->assertSame(
            1,
            Role::query()->where('empresa_id', $empresa->id)->where('name', 'Gestor')->count(),
        );
        $this->assertSame(
            1,
            Role::query()->where('empresa_id', $empresa->id)->where('name', 'Operador')->count(),
        );
    }

    public function test_papeis_operacionais_sao_isolados_por_empresa(): void
    {
        $empresaA = Empresa::create([
            'nome_comercial' => 'Empresa Operacional A',
            'nif' => '630200105',
        ]);
        $empresaB = Empresa::create([
            'nome_comercial' => 'Empresa Operacional B',
            'nif' => '630200106',
        ]);

        PapeisArmazem::provisionar((int) $empresaA->id);
        PapeisArmazem::provisionar((int) $empresaB->id);

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId((int) $empresaA->id);
        $gestorA = Role::query()->where('empresa_id', $empresaA->id)->where('name', 'Gestor')->firstOrFail();
        $operadorA = Role::query()->where('empresa_id', $empresaA->id)->where('name', 'Operador')->firstOrFail();

        $registrar->setPermissionsTeamId((int) $empresaB->id);
        $gestorB = Role::query()->where('empresa_id', $empresaB->id)->where('name', 'Gestor')->firstOrFail();
        $operadorB = Role::query()->where('empresa_id', $empresaB->id)->where('name', 'Operador')->firstOrFail();

        $this->assertNotSame($gestorA->id, $gestorB->id);
        $this->assertNotSame($operadorA->id, $operadorB->id);
    }
}
