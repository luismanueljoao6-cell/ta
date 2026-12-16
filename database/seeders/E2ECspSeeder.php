<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Empresa;
use Modules\Core\Models\User;
use Modules\Core\Services\DoisFatoresService;

class E2ECspSeeder extends Seeder
{
    public function run(): void
    {
        $empresa = Empresa::updateOrCreate(
            ['nif' => '570000086'],
            ['nome_comercial' => 'Empresa E2E de Segurança'],
        );

        $utilizador = User::updateOrCreate(
            ['email' => 'e2e-seguranca@teste.ao'],
            [
                'empresa_id' => $empresa->id,
                'name' => 'Utilizador E2E Segurança',
                'password' => 'Senha-E2E-2026!',
                'ativo' => true,
            ],
        );

        $utilizadorComDoisFatores = User::updateOrCreate(
            ['email' => 'e2e-2fa@teste.ao'],
            [
                'empresa_id' => $empresa->id,
                'name' => 'Utilizador E2E Dois Fatores',
                'password' => 'Senha-E2E-2026!',
                'ativo' => true,
            ],
        );

        // Repor sempre a fixture: cada execução começa com o mesmo estado.
        $servicoDoisFatores = app(DoisFatoresService::class);

        $utilizadorComDoisFatores->forceFill([
            'two_factor_secret' => $servicoDoisFatores->gerarSegredo(),
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => [
                hash_hmac(
                    'sha256',
                    'E2ERECUPXY',
                    (string) config('app.key'),
                ),
            ],
            'two_factor_ultimo_passo' => null,
        ])->save();

        DB::table('sessions')->updateOrInsert(
            ['id' => str_repeat('a', 40)],
            [
                'user_id' => $utilizador->id,
                'ip_address' => '192.0.2.86',
                'user_agent' => 'Playwright E2E - sessao remota de teste',
                'payload' => base64_encode(serialize([])),
                'last_activity' => now()->timestamp,
            ],
        );
    }
}
