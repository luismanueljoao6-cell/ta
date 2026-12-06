<?php

namespace Modules\\Core\\Tests\\Feature;

use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Modules\\Core\\Models\\Empresa;
use Modules\\Core\\Models\\User;
use Modules\\Core\\Support\\PapeisCore;
use Modules\\Faturacao\\Support\\PapeisFaturacao;
use Spatie\\Permission\\Models\\Role;
use Spatie\\Permission\\PermissionRegistrar;
use Tests\\TestCase;

class ConsultaCapacidadesEfetivasTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_lista_mostra_papel_e_capacidades_realmente_efetivas_por_modulo(): void
    {
        $empresa = Empresa::create([
            'nome_comercial' => 'Empresa Consulta de Acessos',
            'nif' => '500000026',
        ]);

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId((int) $empresa->id);

        PapeisCore::provisionar((int) $empresa->id);
        PapeisFaturacao::provisionar((int) $empresa->id);

        $administrador = User::create([
            'empresa_id' => $empresa->id,
            'name' => 'Administrador de Teste',
            'email' => 'admin-consulta-acessos@example.test',
            'password' => 'Senha-Forte-123!',
            'ativo' => true,
        ]);

        $gestor = User::create([
            'empresa_id' => $empresa->id,
            'name' => 'Gestor de Teste',
            'email' => 'gestor-consulta-acessos@example.test',
            'password' => 'Senha-Forte-123!',
            'ativo' => true,
        ]);

        $papelAdministrador = Role::query()
            ->where('empresa_id', $empresa->id)
            ->where('name', 'Administrador')
            ->firstOrFail();
        $papelGestor = Role::query()
            ->where('empresa_id', $empresa->id)
            ->where('name', 'Gestor')
            ->firstOrFail();

        $administrador->assignRole($papelAdministrador);
        $gestor->assignRole($papelGestor);
        $registrar->forgetCachedPermissions();

        $resposta = $this->actingAs($administrador)
            ->get(route('core.utilizadores.index'));

        $resposta->assertOk()
            ->assertSee('Gestor de Teste')
            ->assertSee('Papel:')
            ->assertSee('Gestor')
            ->assertSee('Consultar documentos de faturação')
            ->assertSee('Emitir documentos de faturação')
            ->assertSee('Gerir operações fiscais, séries e SAF-T (AO)');
    }

    public function test_conta_inativa_e_apresentada_sem_capacidades_efetivas(): void
    {
        $empresa = Empresa::create([
            'nome_comercial' => 'Empresa Conta Inativa',
            'nif' => '500000027',
        ]);

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId((int) $empresa->id);

        PapeisCore::provisionar((int) $empresa->id);
        PapeisFaturacao::provisionar((int) $empresa->id);

        $administrador = User::create([
            'empresa_id' => $empresa->id,
            'name' => 'Administrador Inativo Teste',
            'email' => 'admin-inativo-consulta@example.test',
            'password' => 'Senha-Forte-123!',
            'ativo' => true,
        ]);

        $inativo = User::create([
            'empresa_id' => $empresa->id,
            'name' => 'Gestor Inativo',
            'email' => 'gestor-inativo-consulta@example.test',
            'password' => 'Senha-Forte-123!',
            'ativo' => false,
        ]);

        $papelAdministrador = Role::query()
            ->where('empresa_id', $empresa->id)
            ->where('name', 'Administrador')
            ->firstOrFail();
        $papelGestor = Role::query()
            ->where('empresa_id', $empresa->id)
            ->where('name', 'Gestor')
            ->firstOrFail();

        $administrador->assignRole($papelAdministrador);
        $inativo->assignRole($papelGestor);
        $registrar->forgetCachedPermissions();

        $this->actingAs($administrador)
            ->get(route('core.utilizadores.index'))
            ->assertOk()
            ->assertSee('Gestor Inativo')
            ->assertSee('Conta inativa; sem capacidades efetivas.');
    }
}
