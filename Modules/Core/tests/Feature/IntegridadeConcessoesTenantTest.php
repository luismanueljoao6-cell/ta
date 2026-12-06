<?php

namespace Modules\\Core\\Tests\\Feature;

use Illuminate\\Database\\QueryException;
use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Illuminate\\Support\\Facades\\DB;
use Modules\\Core\\Models\\Empresa;
use Modules\\Core\\Models\\User;
use Spatie\\Permission\\Models\\Permission;
use Tests\\TestCase;

class IntegridadeConcessoesTenantTest extends TestCase
{
    use RefreshDatabase;

    private function criarEmpresaEUtilizador(string $nif): array
    {
        $empresa = Empresa::create([
            'nome_comercial' => 'Empresa '.$nif,
            'nif' => $nif,
        ]);

        $utilizador = User::create([
            'empresa_id' => $empresa->id,
            'name' => 'Utilizador '.$nif,
            'email' => $nif.'@teste.ao',
            'password' => 'Senha-Forte-123!',
            'ativo' => true,
        ]);

        return [$empresa, $utilizador];
    }

    private function inserirConcessao(int $empresaId, int $destinatarioId, ?int $concedenteId): void
    {
        $permissao = Permission::firstOrCreate([
            'name' => 'core.utilizadores.ver',
            'guard_name' => 'web',
        ]);

        DB::table('concessoes_permissoes')->insert([
            'empresa_id' => $empresaId,
            'utilizador_id' => $destinatarioId,
            'permissao_id' => $permissao->id,
            'concedida_por_id' => $concedenteId,
            'ativa' => true,
            'concedida_em' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_concessao_valida_utilizadores_da_mesma_empresa(): void
    {
        [$empresa, $destinatario] = $this->criarEmpresaEUtilizador('650000001');
        $concedente = User::create([
            'empresa_id' => $empresa->id,
            'name' => 'Concedente',
            'email' => 'concedente@teste.ao',
            'password' => 'Senha-Forte-123!',
            'ativo' => true,
        ]);

        // Uma concessão válida tem destinatário e autor no mesmo tenant.
        DB::table('concessoes_permissoes')->insert([
            'empresa_id' => $empresa->id,
            'utilizador_id' => $destinatario->id,
            'permissao_id' => Permission::firstOrCreate([
                'name' => 'core.utilizadores.ver',
                'guard_name' => 'web',
            ])->id,
            'concedida_por_id' => $concedente->id,
            'ativa' => true,
            'concedida_em' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertDatabaseHas('concessoes_permissoes', [
            'empresa_id' => $empresa->id,
            'utilizador_id' => $destinatario->id,
        ]);
    }

    public function test_base_de_dados_rejeita_destinatario_de_outro_tenant(): void
    {
        [$empresaA] = $this->criarEmpresaEUtilizador('650000003');
        [$empresaB, $utilizadorB] = $this->criarEmpresaEUtilizador('650000004');

        $this->expectException(QueryException::class);

        $this->inserirConcessao((int) $empresaA->id, (int) $utilizadorB->id, null);
    }

    public function test_base_de_dados_rejeita_concedente_de_outro_tenant(): void
    {
        [$empresaA, $destinatarioA] = $this->criarEmpresaEUtilizador('650000005');
        [, $concedenteB] = $this->criarEmpresaEUtilizador('650000006');

        $this->expectException(QueryException::class);

        $this->inserirConcessao((int) $empresaA->id, (int) $destinatarioA->id, (int) $concedenteB->id);
    }
}
