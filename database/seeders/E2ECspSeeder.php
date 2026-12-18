<?php

namespace Database\\Seeders;

use Illuminate\\Database\\Seeder;
use Modules\\Core\\Models\\Empresa;
use Modules\\Core\\Models\\User;
use RuntimeException;

/**
 * Cria uma conta descartável para os testes CSP no browser.
 *
 * Só pode correr em APP_ENV=testing e exige uma palavra-passe efémera
 * fornecida pelo workflow. Nunca reutiliza credenciais de produção.
 */
class E2ECspSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('testing')) {
            throw new RuntimeException('O seeder E2E CSP só pode correr em ambiente testing.');
        }

        $email = (string) env('E2E_CSP_EMAIL');
        $password = (string) env('E2E_CSP_PASSWORD');

        if ($email === '' || $password === '') {
            throw new RuntimeException('E2E_CSP_EMAIL e E2E_CSP_PASSWORD são obrigatórios.');
        }

        $empresa = Empresa::query()->updateOrCreate(
            ['nif' => '999000001'],
            [
                'nome_comercial' => 'Empresa de testes CSP',
                'estado_subscricao' => 'trial',
                'subscricao_expira_em' => null,
            ],
        );

        $utilizador = User::query()->updateOrCreate(
            ['email' => $email],
            [
                'empresa_id' => $empresa->id,
                'name' => 'Utilizador E2E CSP',
                'password' => $password,
                'ativo' => true,
            ],
        );

        // A rota de negócio exige e-mail verificado quando essa política é ativada.
        $utilizador->forceFill(['email_verified_at' => now()])->save();
    }
}
