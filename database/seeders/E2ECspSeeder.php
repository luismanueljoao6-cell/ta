<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Notification;
use Modules\Core\Services\RegistoEmpresaService;
use RuntimeException;

/**
 * Cria uma conta descartável com os serviços e permissões reais para os testes CSP no browser.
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

        // O registo real cria o tenant, atribui Administrador e executa os
        // provisionadores oficiais dos serviços escolhidos (incluindo Armazém,
        // que acompanha Faturação). As notificações não devem sair do ambiente E2E.
        Notification::fake();

        $utilizador = app(RegistoEmpresaService::class)->registar(
            [
                'nome_comercial' => 'Empresa de testes CSP',
                'nif' => '999000001',
            ],
            [
                'name' => 'Utilizador E2E CSP',
                'email' => $email,
                'password' => $password,
            ],
            ['faturacao', 'atelier', 'estudio'],
        );

        // As rotas de negócio podem exigir e-mail verificado.
        $utilizador->forceFill(['email_verified_at' => now()])->save();
    }
}
