<?php

namespace Modules\Core\Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Modules\Core\Jobs\ProcessNotificationJob;
use Modules\Core\Models\Empresa;
use Modules\Core\Models\NotificationAttempt;
use Modules\Core\Models\NotificationOutbox;
use Modules\Core\Notifications\Contracts\NotificationChannel;
use Modules\Core\Notifications\DTO\NotificationSendResult;
use Modules\Core\Notifications\NotificationChannelRegistry;
use Modules\Core\Notifications\NotificationDispatcher;
use Modules\Core\Notifications\NotificationProcessor;
use Modules\Core\Services\TenantManager;
use Tests\TestCase;

/**
 * O recuperador da Outbox só existia como comando manual: linhas perdidas e
 * leases expirados ficavam presos para sempre. Agora corre agendado, e
 * --min-age evita empilhar um job por minuto para a mesma linha.
 */
class OutboxRecuperacaoAgendadaTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        $this->empresa = Empresa::create(['nome_comercial' => 'Empresa Recuperação', 'nif' => '100000501']);

        app(NotificationChannelRegistry::class)->register(new class implements NotificationChannel
        {
            public function identifier(): string
            {
                return 'teste.recuperacao';
            }

            public function send(NotificationOutbox $notification): NotificationSendResult
            {
                return NotificationSendResult::accepted('teste');
            }
        });
    }

    public function test_a_recuperacao_da_outbox_esta_agendada_de_minuto_a_minuto(): void
    {
        $eventos = collect(app(Schedule::class)->events())
            ->filter(fn ($evento) => str_contains((string) $evento->command, 'notifications:recover'));

        $this->assertCount(1, $eventos, 'Sem agendamento, linhas perdidas e leases expirados ficam presos para sempre.');

        $evento = $eventos->first();
        $this->assertSame('* * * * *', $evento->expression);
        $this->assertStringContainsString('--min-age=', $evento->command);
        $this->assertTrue($evento->withoutOverlapping);
    }

    public function test_min_age_nao_reagenda_linhas_recentes_nem_empilha_jobs_a_cada_passagem(): void
    {
        $recente = $this->novaNotificacao('min-age-recente');
        $parada = $this->novaNotificacao('min-age-parada');
        NotificationOutbox::withoutGlobalScopes()->whereKey($parada->id)->update(['updated_at' => now()->subMinutes(5)]);

        Queue::fake(); // esquece os jobs iniciais
        Artisan::call('notifications:recover', ['--min-age' => 60]);

        $this->assertSame(
            [$parada->id],
            Queue::pushed(ProcessNotificationJob::class)->map(fn ($job) => $job->notificationId)->all(),
            'Só a linha parada há mais de --min-age é reagendada.'
        );

        Queue::fake();
        Artisan::call('notifications:recover', ['--min-age' => 60]);

        Queue::assertNothingPushed(); // a linha foi marcada na passagem anterior
        $this->assertNotNull($recente->fresh());
    }

    public function test_recuperacao_de_lease_usa_contexto_da_empresa_e_repoe_contexto_anterior(): void
    {
        $notificacao = $this->novaNotificacao('lease-contexto');
        $tenant = app(TenantManager::class);

        $tenant->comEmpresa((int) $this->empresa->id, function () use ($notificacao): void {
            $notificacao->forceFill([
                'status' => NotificationOutbox::STATUS_PROCESSING,
                'locked_at' => now()->subSeconds(NotificationProcessor::LEASE_SEGUNDOS + 10),
                'lock_token' => 'lease-expirado',
            ])->save();

            NotificationAttempt::create([
                'empresa_id' => $this->empresa->id,
                'notification_outbox_id' => $notificacao->id,
                'attempt_number' => 1,
                'status' => 'processing',
                'started_at' => now()->subMinutes(10),
            ]);
        });

        $tenant->set((int) $this->empresa->id);
        Queue::fake();

        Artisan::call('notifications:recover');

        $this->assertSame((int) $this->empresa->id, $tenant->id());
        $this->assertFalse($tenant->emBypass());
        $this->assertSame(NotificationOutbox::STATUS_UNKNOWN_RESULT, $notificacao->fresh()->status);
        $this->assertSame('abandoned', NotificationAttempt::withoutGlobalScopes()
            ->where('notification_outbox_id', $notificacao->id)
            ->value('status'));
        Queue::assertNothingPushed();
    }

    public function test_processing_sem_locked_at_e_marcado_como_resultado_desconhecido_sem_reenvio(): void
    {
        $notificacao = $this->novaNotificacao('lease-sem-lock');

        $this->empresa->id;
        app(TenantManager::class)->comEmpresa((int) $this->empresa->id, function () use ($notificacao): void {
            $notificacao->forceFill([
                'status' => NotificationOutbox::STATUS_PROCESSING,
                'locked_at' => null,
                'lock_token' => null,
            ])->save();

            NotificationAttempt::create([
                'empresa_id' => $this->empresa->id,
                'notification_outbox_id' => $notificacao->id,
                'attempt_number' => 1,
                'status' => 'processing',
                'started_at' => now()->subMinutes(10),
            ]);
        });

        Queue::fake();

        Artisan::call('notifications:recover');

        $this->assertSame(
            NotificationOutbox::STATUS_UNKNOWN_RESULT,
            $notificacao->fresh()->status,
            'Um estado processing sem lease deve ser tratado como abandonado.'
        );
        $this->assertSame('abandoned', NotificationAttempt::withoutGlobalScopes()
            ->where('notification_outbox_id', $notificacao->id)
            ->value('status'));
        Queue::assertNothingPushed();
    }

    private function novaNotificacao(string $chave): NotificationOutbox
    {
        return app(TenantManager::class)->semTenant(fn () => app(NotificationDispatcher::class)->dispatch(
            channel: 'teste.recuperacao',
            recipient: '+244923000000',
            payload: ['message' => "Mensagem {$chave}"],
            idempotencyKey: $chave,
            empresaId: $this->empresa->id,
        ));
    }
}
