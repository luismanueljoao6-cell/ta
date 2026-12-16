<?php

namespace Database\\Seeders;

use Illuminate\\Database\\Seeder;
use Illuminate\\Support\\Facades\\DB;
use Modules\\Core\\Models\\Empresa;
use Modules\\Core\\Models\\User;

class E2ECspSeeder extends Seeder
{
    public function run(): void
    {
        $empresa = Empresa::firstOrCreate(
            ['nif' => '570000086'],
            ['nome_comercial' => 'Empresa E2E de Segurança'],
        );

        $utilizador = User::firstOrCreate(
            ['email' => 'e2e-seguranca@teste.ao'],
            [
                'empresa_id' => $empresa->id,
                'name' => 'Utilizador E2E Segurança',
                'password' => 'Senha-E2E-2026!',
                'email_verified_at' => now(),
                'ativo' => true,
            ],
        );

        DB::table('sessions')->updateOrInsert(
            ['id' => str_repeat('a', 40)],
            [
                'user_id' => $utilizador->id,
                'ip_address' => '192.0.2.86',
                'user_agent' => 'Playwright E2E — sessão remota de teste',
                'payload' => base64_encode(serialize([])),
                'last_activity' => now()->timestamp,
            ],
        );
    }
}
