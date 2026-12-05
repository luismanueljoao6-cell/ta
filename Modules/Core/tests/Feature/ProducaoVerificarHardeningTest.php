<?php

namespace Modules\\Core\\Tests\\Feature;

use Tests\\TestCase;

class ProducaoVerificarHardeningTest extends TestCase
{
    public function test_sqlite_nao_e_aceite_como_base_de_dados_de_producao(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.driver' => 'sqlite']);
        $this->artisan('core:producao-verificar')
            ->expectsOutputToContain('não suportado para produção; usar MySQL/MariaDB')
            ->assertExitCode(1);
    }

    public function test_postgres_nao_e_aceite_como_driver_de_producao(): void
    {
        config(['database.default' => 'pgsql', 'database.connections.pgsql.driver' => 'pgsql']);
        $this->artisan('core:producao-verificar')
            ->expectsOutputToContain('não suportado para produção; usar MySQL/MariaDB')
            ->assertExitCode(1);
    }

    public function test_fila_deferred_e_rejeitada(): void
    {
        config(['queue.default' => 'deferred']);
        $this->artisan('core:producao-verificar')
            ->expectsOutputToContain('não garante processamento persistente')
            ->assertExitCode(1);
    }

    public function test_failover_e_rejeitado_se_um_destino_nao_for_persistente(): void
    {
        config([
            'queue.default' => 'failover',
            'queue.connections.failover.driver' => 'failover',
            'queue.connections.failover.connections' => ['database', 'deferred'],
            'queue.connections.deferred.driver' => 'deferred',
        ]);
        $this->artisan('core:producao-verificar')
            ->expectsOutputToContain('não garante processamento persistente')
            ->assertExitCode(1);
    }

    public function test_cookie_secure_null_nao_passa(): void
    {
        config(['session.secure' => null]);
        $this->artisan('core:producao-verificar')
            ->expectsOutputToContain('SESSION_SECURE_COOKIE tem de ser true.')
            ->assertExitCode(1);
    }

    public function test_canais_de_stack_sao_verificados_individualmente(): void
    {
        config([
            'logging.default' => 'stack',
            'logging.channels.stack.channels' => ['single', 'daily'],
            'logging.channels.single.level' => 'warning',
            'logging.channels.daily.level' => null,
        ]);
        $this->artisan('core:producao-verificar')
            ->expectsOutputToContain('Nível de log ausente ou desconhecido no canal «daily».')
            ->assertExitCode(1);
    }

    public function test_chave_de_cifra_invalida_e_rejeitada_sem_expor_o_valor(): void
    {
        config(['app.key' => 'segredo-invalido-nao-registar']);
        $this->artisan('core:producao-verificar')
            ->expectsOutputToContain('APP_KEY ausente, malformada ou incompatível')
            ->doesntExpectOutputToContain('segredo-invalido-nao-registar')
            ->assertExitCode(1);
    }

    public function test_modo_estrito_faz_avisos_falharem(): void
    {
        config([
            'core.tenant.escritas_sem_contexto' => 'avisar',
            'core.seguranca.csp_modo' => 'report-only',
        ]);
        $this->artisan('core:producao-verificar', ['--estrito' => true])
            ->expectsOutputToContain('Ambiente NÃO pronto para produção.')
            ->assertExitCode(1);
    }
}
