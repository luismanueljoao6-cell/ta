<?php

namespace Modules\Core\Tests\Feature;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Modules\Core\Events\NotificationStateChanged;
use Modules\Core\Jobs\ProcessNotificationJob;
use Modules\Core\Models\Empresa;
use Modules\Core\Models\NotificationAttempt;
use Modules\Core\Models\NotificationOutbox;
use Modules\Core\Notifications\Contracts\NotificationChannel;
use Modules\Core\Notifications\DTO\NotificationSendResult;
use Modules\Core\Notifications\Exceptions\ResultadoIndeterminadoException;
use Modules\Core\Notifications\NotificationChannelRegistry;
use Modules\Core\Notifications\NotificationDispatcher;
use Modules\Core\Notifications\NotificationProcessor;
use Modules\Core\Services\TenantManager;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Garantias do processador da Outbox que se podem provar sem um fornecedor
 * real: uma mensagem aceite nunca é reenviada por um job repetido; um worker
 * antigo nunca sobrepõe o resultado de uma tentativa já recuperada; uma
 * falha noutro módulo nunca desfaz o estado já confirmado; e uma empresa
 * nunca processa notificações de outra.
 *
 * Não se promete «exatamente uma vez»: se o lease expira a meio de um envio, o
 * resultado é desconhecido e a notificação fica em «unknown_result», sem
 * reenvio automático até haver reconciliação ou decisão controlada.
 */
class NotificationProcessorTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private Empresa $outraEmpresa;

    private CanalDeTeste $canal;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        $this->empresa = Empresa::create(['nome_comercial' => 'Empresa A', 'nif' => '100000401']);
        $this->outraEmpresa = Empresa::create(['nome_comercial' => 'Empresa B', 'nif' => '100000402']);

        $this->canal = new CanalDeTeste;
        app(NotificationChannelRegistry::class)->register($this->canal);
    }

    // ---------------------------------------------------------------------
    public function test_processador_define_e_restaura_tenant_bypass_e_team_do_spatie(): void
    {
        $notificacao = $this->novaNotificacao('chave-contexto-processador');
        $tenants = app(TenantManager::class);
        $registrar = app(PermissionRegistrar::class);
        $observado = [];

        $this->canal->aoEnviar = function () use ($tenants, $registrar, &$observado): NotificationSendResult {
            $observado = [
                'tenant_id' => $tenants->id(),
                'bypass' => $tenants->emBypass(),
                'team_id' => $registrar->getPermissionsTeamId(),
            ];

            return NotificationSendResult::accepted('teste', 'msg-contexto');
        };

        // Simula o driver sync a executar dentro de um bypass global.
        $tenants->semTenant(function () use ($notificacao, $tenants, $registrar): void {
            $this->assertTrue($tenants->emBypass());
            $this->assertNull($tenants->id());
            $this->assertNull($registrar->getPermissionsTeamId());

            $this->processar($notificacao);

            // O contexto exterior tem de ficar exatamente como estava.
            $this->assertTrue($tenants->emBypass());
            $this->assertNull($tenants->id());
            $this->assertNull($registrar->getPermissionsTeamId());
        });

        $this->assertSame((int) $this->empresa->id, $observado['tenant_id']);
        $this->assertFalse($observado['bypass']);
        $this->assertSame((int) $this->empresa->id, $observado['team_id']);
    }

    // Uma mensagem já entregue ao fornecedor nunca volta a ser enviada
    // ---------------------------------------------------------------------

    public function test_um_segundo_job_nao_reenvia_uma_notificacao_ja_aceite(): void
    {
        $notificacao = $this->novaNotificacao('chave-aceite');

        // O job original e o job reagendado pelo recuperador chegam ao worker um a seguir ao outro.
        $this->processar($notificacao);
        $this->processar($notificacao);

        $this->assertSame(1, $this->canal->envios, 'O fornecedor só pode receber a mensagem uma vez.');
        $notificacao->refresh();
        $this->assertSame(NotificationOutbox::STATUS_ACCEPTED, $notificacao->status);
        $this->assertSame(1, $notificacao->attempts);
        $this->assertSame(1, $this->tentativas($notificacao)->count());
    }

    public function test_um_job_repetido_nao_converte_uma_notificacao_aceite_em_dead_letter(): void
    {
        // Aceite precisamente na última tentativa permitida.
        $notificacao = $this->novaNotificacao('chave-ultima-tentativa', maxAttempts: 2);
        $notificacao->forceFill([
            'status' => NotificationOutbox::STATUS_ACCEPTED,
            'attempts' => 2,
            'accepted_at' => now(),
            'provider_message_id' => 'msg-original',
        ])->save();

        Event::fake([NotificationStateChanged::class]);

        $this->processar($notificacao);

        $notificacao->refresh();
        $this->assertSame(NotificationOutbox::STATUS_ACCEPTED, $notificacao->status);
        $this->assertSame('msg-original', $notificacao->provider_message_id);
        $this->assertSame(0, $this->canal->envios);
        Event::assertNotDispatched(NotificationStateChanged::class);
    }

    public function test_estados_entregue_e_lido_tambem_nao_sao_reenviados(): void
    {
        foreach ([NotificationOutbox::STATUS_DELIVERED, NotificationOutbox::STATUS_READ] as $indice => $estado) {
            $notificacao = $this->novaNotificacao("chave-{$estado}");
            $notificacao->forceFill(['status' => $estado, 'attempts' => 1])->save();

            $this->processar($notificacao);

            $this->assertSame($estado, $notificacao->fresh()->status);
        }

        $this->assertSame(0, $this->canal->envios);
    }

    // ---------------------------------------------------------------------
    // Um problema noutro módulo nunca desfaz o estado já confirmado
    // ---------------------------------------------------------------------

    public function test_falha_de_um_listener_nao_desfaz_o_estado_aceite_nem_provoca_reenvio(): void
    {
        Event::listen(NotificationStateChanged::class, function (): void {
            throw new RuntimeException('listener de outro módulo avariado');
        });

        $notificacao = $this->novaNotificacao('chave-listener');
        $jobsAntes = Queue::pushed(ProcessNotificationJob::class)->count();

        $this->processar($notificacao);

        // O fornecedor aceitou a mensagem: o estado fica registado, mesmo com o listener avariado.
        $notificacao->refresh();
        $this->assertSame(NotificationOutbox::STATUS_ACCEPTED, $notificacao->status);
        $this->assertNull($notificacao->lock_token);
        $this->assertSame('accepted', $this->tentativas($notificacao)->first()->status);

        // E nem o recuperador nem um job repetido voltam a enviá-la.
        Artisan::call('notifications:recover');
        $this->assertCount($jobsAntes, Queue::pushed(ProcessNotificationJob::class), 'O recuperador não pode reagendar uma mensagem aceite.');

        $this->processar($notificacao);
        $this->assertSame(1, $this->canal->envios);
    }

    // ---------------------------------------------------------------------
    // Lease expirado = resultado desconhecido: nunca se reenvia automaticamente
    // ---------------------------------------------------------------------

    public function test_lease_expirado_a_meio_do_envio_nao_provoca_segundo_envio(): void
    {
        $notificacao = $this->novaNotificacao('chave-worker-antigo');

        // Durante o envio do worker 1 o lease expira e um segundo worker tenta recuperar a mensagem.
        $this->canal->aoEnviar = function (NotificationOutbox $enviada, int $numeroDoEnvio) use ($notificacao): NotificationSendResult {
            if ($numeroDoEnvio === 1) {
                $this->expirarLease($notificacao);
                $this->processar($notificacao);
            }

            return NotificationSendResult::accepted('teste', "msg-{$numeroDoEnvio}");
        };

        $this->processar($notificacao);

        $notificacao->refresh();
        $this->assertSame(1, $this->canal->envios, 'Um lease expirado nunca provoca um segundo envio.');
        $this->assertSame(NotificationOutbox::STATUS_UNKNOWN_RESULT, $notificacao->status);
        $this->assertNull($notificacao->provider_message_id, 'O worker antigo não pode sobrepor o estado de resultado desconhecido.');
        $this->assertSame(1, $notificacao->attempts);
        $this->assertNotSame('accepted', $this->tentativas($notificacao)->firstWhere('attempt_number', 1)->status);
    }

    public function test_falha_tardia_de_um_worker_antigo_nao_agenda_retry(): void
    {
        $notificacao = $this->novaNotificacao('chave-falha-tardia');
        $jobsAntes = Queue::pushed(ProcessNotificationJob::class)->count();

        $this->canal->aoEnviar = function (NotificationOutbox $enviada, int $numeroDoEnvio) use ($notificacao): NotificationSendResult {
            $this->expirarLease($notificacao);
            $this->processar($notificacao);

            throw new RuntimeException('o worker antigo só falha depois de o lease ter expirado');
        };

        $this->processar($notificacao);

        $notificacao->refresh();
        $this->assertSame(1, $this->canal->envios);
        $this->assertSame(NotificationOutbox::STATUS_UNKNOWN_RESULT, $notificacao->status);
        $this->assertStringContainsString('Resultado desconhecido', (string) $notificacao->last_error, 'A falha tardia do worker antigo não pode ser registada por cima.');
        $this->assertCount($jobsAntes, Queue::pushed(ProcessNotificationJob::class), 'A falha tardia não pode agendar um retry.');
    }

    public function test_lease_ativo_impede_um_segundo_worker_e_lease_expirado_deixa_resultado_desconhecido(): void
    {
        $notificacao = $this->novaNotificacao('chave-lease');
        $notificacao->forceFill([
            'status' => NotificationOutbox::STATUS_PROCESSING,
            'attempts' => 1,
            'locked_at' => now()->subSeconds(30),
            'lock_token' => 'worker-vivo',
        ])->save();

        $this->processar($notificacao);
        $this->assertSame(0, $this->canal->envios, 'Com o lease ativo ninguém mais pode enviar.');
        $this->assertSame(NotificationOutbox::STATUS_PROCESSING, $notificacao->fresh()->status);

        $this->expirarLease($notificacao);
        $this->processar($notificacao);

        $this->assertSame(0, $this->canal->envios, 'Lease expirado não reenvia: o resultado é desconhecido.');
        $notificacao->refresh();
        $this->assertSame(NotificationOutbox::STATUS_UNKNOWN_RESULT, $notificacao->status);
        $this->assertSame(1, $notificacao->attempts);
        $this->assertNull($notificacao->lock_token);
    }

    public function test_tentativa_perdida_fica_registada_como_abandonada_e_sem_nova_tentativa(): void
    {
        $notificacao = $this->novaNotificacao('chave-abandonada');

        // Um worker reivindicou a notificação e morreu sem concluir.
        $notificacao->forceFill([
            'status' => NotificationOutbox::STATUS_PROCESSING,
            'attempts' => 1,
            'locked_at' => now()->subMinutes(10),
            'lock_token' => 'worker-morto',
        ])->save();
        NotificationAttempt::create([
            'empresa_id' => $this->empresa->id,
            'notification_outbox_id' => $notificacao->id,
            'attempt_number' => 1,
            'status' => 'processing',
            'started_at' => now()->subMinutes(10),
        ]);

        $this->processar($notificacao);

        $primeira = $this->tentativas($notificacao)->firstWhere('attempt_number', 1);
        $this->assertSame('abandoned', $primeira->status, 'O resultado da tentativa perdida é desconhecido e tem de ficar assinalado.');
        $this->assertSame('lease_expired', $primeira->error_code);
        $this->assertNotNull($primeira->finished_at);
        $this->assertNull($this->tentativas($notificacao)->firstWhere('attempt_number', 2), 'Não há segunda tentativa automática.');
        $this->assertSame(0, $this->canal->envios);
    }

    public function test_resultado_desconhecido_nunca_e_reenviado_nem_reagendado(): void
    {
        $notificacao = $this->novaNotificacao('chave-desconhecida');
        $notificacao->forceFill([
            'status' => NotificationOutbox::STATUS_PROCESSING,
            'attempts' => 1,
            'locked_at' => now()->subMinutes(5),
            'lock_token' => 'morto',
        ])->save();

        Event::fake([NotificationStateChanged::class]);
        Queue::fake();

        Artisan::call('notifications:recover');

        $this->assertSame(NotificationOutbox::STATUS_UNKNOWN_RESULT, $notificacao->fresh()->status);
        Queue::assertNothingPushed();
        Event::assertDispatched(NotificationStateChanged::class);

        // Nem um job repetido, nem uma segunda passagem do recuperador, o voltam a enviar.
        $this->processar($notificacao);
        Artisan::call('notifications:recover');

        $this->assertSame(0, $this->canal->envios);
        $this->assertSame(NotificationOutbox::STATUS_UNKNOWN_RESULT, $notificacao->fresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_recuperador_reagenda_pendentes_mas_nunca_aceites_nem_resultados_desconhecidos(): void
    {
        $devida = $this->novaNotificacao('rec-pendente-devida');
        $retry = $this->novaNotificacao('rec-retry-devido');
        $retry->forceFill(['status' => NotificationOutbox::STATUS_RETRY_SCHEDULED, 'attempts' => 1, 'available_at' => now()->subMinute()])->save();
        $futura = $this->novaNotificacao('rec-retry-futuro');
        $futura->forceFill(['status' => NotificationOutbox::STATUS_RETRY_SCHEDULED, 'attempts' => 1, 'available_at' => now()->addHour()])->save();
        $abandonada = $this->novaNotificacao('rec-processing-abandonado');
        $abandonada->forceFill(['status' => NotificationOutbox::STATUS_PROCESSING, 'attempts' => 1, 'locked_at' => now()->subMinutes(5), 'lock_token' => 'morto'])->save();
        $viva = $this->novaNotificacao('rec-processing-vivo');
        $viva->forceFill(['status' => NotificationOutbox::STATUS_PROCESSING, 'attempts' => 1, 'locked_at' => now()->subSeconds(20), 'lock_token' => 'vivo'])->save();
        $aceite = $this->novaNotificacao('rec-aceite');
        $aceite->forceFill(['status' => NotificationOutbox::STATUS_ACCEPTED, 'attempts' => 1])->save();
        $entregue = $this->novaNotificacao('rec-entregue');
        $entregue->forceFill(['status' => NotificationOutbox::STATUS_DELIVERED, 'attempts' => 1])->save();

        Queue::fake(); // esquece os jobs iniciais: só interessam os que o recuperador agendar

        Artisan::call('notifications:recover');

        $reagendadas = Queue::pushed(ProcessNotificationJob::class)->map(fn ($job) => $job->notificationId)->sort()->values()->all();
        $this->assertSame(
            collect([$devida, $retry])->pluck('id')->sort()->values()->all(),
            $reagendadas,
            'Só pendentes devidas e retries devidos são reagendados; um lease abandonado não.'
        );

        $abandonada->refresh();
        $this->assertSame(NotificationOutbox::STATUS_UNKNOWN_RESULT, $abandonada->status);
        $this->assertNull($abandonada->lock_token);
        $this->assertSame('vivo', $viva->fresh()->lock_token, 'Um lease ativo não pode ser tocado.');
    }

    public function test_abandonada_no_limite_de_tentativas_fica_em_resultado_desconhecido_sem_novo_envio(): void
    {
        $notificacao = $this->novaNotificacao('chave-limite', maxAttempts: 2);
        $notificacao->forceFill([
            'status' => NotificationOutbox::STATUS_PROCESSING,
            'attempts' => 2,
            'locked_at' => now()->subMinutes(5),
            'lock_token' => 'morto',
        ])->save();

        Artisan::call('notifications:recover');
        $this->processar($notificacao);

        $this->assertSame(NotificationOutbox::STATUS_UNKNOWN_RESULT, $notificacao->fresh()->status);
        $this->assertSame(0, $this->canal->envios, 'Nunca há um novo envio automático.');
    }

    public function test_recuperador_assinala_abandonadas_e_dead_letter_recentes_para_monitorizacao(): void
    {
        $abandonada = $this->novaNotificacao('mon-abandonada');
        $abandonada->forceFill(['status' => NotificationOutbox::STATUS_PROCESSING, 'attempts' => 1, 'locked_at' => now()->subMinutes(5), 'lock_token' => 'morto'])->save();
        $morta = $this->novaNotificacao('mon-dead-letter');
        $morta->forceFill(['status' => NotificationOutbox::STATUS_DEAD_LETTER, 'attempts' => 5, 'failed_at' => now()->subHour()])->save();
        $antiga = $this->novaNotificacao('mon-dead-letter-antiga');
        $antiga->forceFill(['status' => NotificationOutbox::STATUS_DEAD_LETTER, 'attempts' => 5, 'failed_at' => now()->subDays(3)])->save();

        Log::spy();

        Artisan::call('notifications:recover');

        $saida = Artisan::output(); // só se pode ler uma vez

        $this->assertStringContainsString('abandonadas recuperadas: 1', $saida);
        $this->assertMatchesRegularExpression('/dead letter nas .+: 1\)/u', $saida);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $mensagem, array $contexto = []) => ($contexto['abandonadas'] ?? null) === 1)->once();
        Log::shouldHaveReceived('warning')->withArgs(fn (string $mensagem, array $contexto = []) => ($contexto['dead_letter_24h'] ?? null) === 1)->once();
    }

    public function test_o_timeout_do_fornecedor_cabe_dentro_do_lease(): void
    {
        $job = new ProcessNotificationJob(1, 1);

        $this->assertLessThan($job->timeout, (int) config('atelier.http_timeout_segundos', 15), 'O pedido ao fornecedor tem de acabar antes de o worker ser interrompido.');
        $this->assertLessThan(NotificationProcessor::LEASE_SEGUNDOS, $job->timeout, 'O worker tem de ser interrompido antes de o lease poder ser recuperado por outro.');
    }

    // ---------------------------------------------------------------------
    // Isolamento entre empresas
    // ---------------------------------------------------------------------

    public function test_processador_ignora_notificacoes_de_outra_empresa(): void
    {
        $notificacao = $this->novaNotificacao('chave-isolamento');

        app(NotificationProcessor::class)->process($notificacao->id, $this->outraEmpresa->id);

        $this->assertSame(0, $this->canal->envios);
        $notificacao->refresh();
        $this->assertSame(NotificationOutbox::STATUS_PENDING, $notificacao->status);
        $this->assertSame(0, $notificacao->attempts);
    }

    public function test_dispatcher_recusa_empresa_diferente_do_tenant_e_isola_chaves_por_empresa(): void
    {
        $tenants = app(TenantManager::class);
        $dispatcher = app(NotificationDispatcher::class);

        $tenants->set($this->empresa->id);
        try {
            $dispatcher->dispatch('teste.canal', '+244923000001', ['corpo' => 'x'], 'chave-tenant', empresaId: $this->outraEmpresa->id);
            $this->fail('Devia recusar uma empresa diferente da do tenant atual.');
        } catch (RuntimeException $excecao) {
            $this->assertStringContainsString('tenant', $excecao->getMessage());
        }
        $tenants->clear();

        // Um ID explícito sem tenant nem bypass não concede acesso à Outbox.
        try {
            $dispatcher->dispatch('teste.canal', '+244923000001', ['corpo' => 'x'], 'chave-sem-contexto', empresaId: $this->empresa->id);
            $this->fail('Devia exigir bypass explícito num contexto sem tenant.');
        } catch (RuntimeException $excecao) {
            $this->assertStringContainsString('bypass explícito', $excecao->getMessage());
        }

        // Uma operação de sistema pode percorrer empresas apenas dentro de semTenant().
        [$a, $b] = $tenants->semTenant(fn () => [
            $dispatcher->dispatch('teste.canal', '+244923000001', ['corpo' => 'x'], 'chave-partilhada', empresaId: $this->empresa->id),
            $dispatcher->dispatch('teste.canal', '+244923000002', ['corpo' => 'y'], 'chave-partilhada', empresaId: $this->outraEmpresa->id),
        ]);

        $this->assertNotSame($a->id, $b->id);
        $this->assertSame($this->empresa->id, (int) $a->empresa_id);
        $this->assertSame($this->outraEmpresa->id, (int) $b->empresa_id);
    }

    // ---------------------------------------------------------------------
    // Preparação
    // ---------------------------------------------------------------------
    // Política de retry: nem todas as falhas se repetem
    // ---------------------------------------------------------------------

    public function test_destinatario_invalido_falha_de_vez_sem_retry(): void
    {
        $notificacao = $this->novaNotificacao('chave-destinatario-invalido');
        $jobsAntes = Queue::pushed(ProcessNotificationJob::class)->count();
        $this->canal->aoEnviar = fn (): NotificationSendResult => NotificationSendResult::rejected('teste', 'Número inválido.', 'invalid_recipient', 400);

        $this->processar($notificacao);

        $notificacao->refresh();
        $this->assertSame(NotificationOutbox::STATUS_FAILED, $notificacao->status);
        $this->assertSame(1, $this->canal->envios);
        $this->assertCount($jobsAntes, Queue::pushed(ProcessNotificationJob::class), 'Falha definitiva não agenda retry.');
    }

    public function test_credenciais_invalidas_bloqueiam_e_geram_alerta_sem_expor_o_destinatario(): void
    {
        Log::spy();
        $notificacao = $this->novaNotificacao('chave-credenciais');
        $jobsAntes = Queue::pushed(ProcessNotificationJob::class)->count();
        $this->canal->aoEnviar = fn (): NotificationSendResult => NotificationSendResult::rejected('teste', 'Unauthorized', null, 401);

        $this->processar($notificacao);

        $this->assertSame(NotificationOutbox::STATUS_FAILED, $notificacao->fresh()->status);
        $this->assertCount($jobsAntes, Queue::pushed(ProcessNotificationJob::class));
        Log::shouldHaveReceived('critical')->once()->withArgs(
            fn (string $mensagem, array $contexto): bool => ! str_contains(json_encode($contexto), '+244923000000')
                && ($contexto['response_code'] ?? null) === 401
        );
    }

    public function test_limite_do_fornecedor_agenda_retry_respeitando_o_retry_after(): void
    {
        $notificacao = $this->novaNotificacao('chave-limite');
        $this->canal->aoEnviar = fn (): NotificationSendResult => NotificationSendResult::rejected('teste', 'Too many requests', 'rate_limited', 429, ['retry_after' => 300]);

        $this->processar($notificacao);

        $notificacao->refresh();
        $this->assertSame(NotificationOutbox::STATUS_RETRY_SCHEDULED, $notificacao->status);
        $this->assertTrue($notificacao->available_at->gte(now()->addSeconds(295)), 'Deve esperar pelo menos o retry_after.');
    }

    public function test_payload_invalido_lancado_pelo_canal_nao_e_repetido(): void
    {
        $notificacao = $this->novaNotificacao('chave-payload-invalido');
        $jobsAntes = Queue::pushed(ProcessNotificationJob::class)->count();
        $this->canal->aoEnviar = function (): NotificationSendResult {
            throw new \InvalidArgumentException('Payload.message é obrigatório.');
        };

        $this->processar($notificacao);

        $this->assertSame(NotificationOutbox::STATUS_FAILED, $notificacao->fresh()->status);
        $this->assertCount($jobsAntes, Queue::pushed(ProcessNotificationJob::class));
    }

    public function test_mensagens_de_excecao_nunca_sao_persistidas_na_outbox(): void
    {
        $notificacao = $this->novaNotificacao('chave-erro-sensivel');
        $segredo = 'token-privado-NAO-PERSISTIR';

        $this->canal->aoEnviar = function () use ($segredo): NotificationSendResult {
            throw new RuntimeException($segredo);
        };

        $this->processar($notificacao);

        $notificacao->refresh();
        $tentativa = $this->tentativas($notificacao)->firstOrFail();

        $this->assertSame(NotificationOutbox::STATUS_RETRY_SCHEDULED, $notificacao->status);
        $this->assertStringNotContainsString($segredo, (string) $notificacao->last_error);
        $this->assertStringNotContainsString($segredo, (string) $tentativa->error_message);
        $this->assertSame('Falha interna ao processar a notificação.', $notificacao->last_error);
        $this->assertSame('Falha interna ao processar a notificação.', $tentativa->error_message);
    }

    public function test_excecao_de_resultado_indeterminado_nao_persiste_a_mensagem_original(): void
    {
        $notificacao = $this->novaNotificacao('chave-indeterminado-sensivel');
        $segredo = 'resposta-com-dados-pessoais-NAO-PERSISTIR';

        $this->canal->aoEnviar = function () use ($segredo): NotificationSendResult {
            throw new ResultadoIndeterminadoException($segredo);
        };

        $this->processar($notificacao);

        $notificacao->refresh();
        $tentativa = $this->tentativas($notificacao)->firstOrFail();

        $this->assertSame(NotificationOutbox::STATUS_UNKNOWN_RESULT, $notificacao->status);
        $this->assertStringNotContainsString($segredo, (string) $notificacao->last_error);
        $this->assertStringNotContainsString($segredo, (string) $tentativa->error_message);
        $this->assertStringContainsString('Resultado indeterminado no fornecedor', (string) $notificacao->last_error);
    }

    public function test_erro_temporario_continua_com_backoff_e_dead_letter_no_limite(): void
    {
        $notificacao = $this->novaNotificacao('chave-temporario', 1);
        $this->canal->aoEnviar = fn (): NotificationSendResult => NotificationSendResult::rejected('teste', 'Indisponível', null, 503);

        $this->processar($notificacao);

        $this->assertSame(NotificationOutbox::STATUS_DEAD_LETTER, $notificacao->fresh()->status);
    }

    // ---------------------------------------------------------------------

    private function novaNotificacao(string $chave, int $maxAttempts = 5): NotificationOutbox
    {
        return app(TenantManager::class)->semTenant(fn () => app(NotificationDispatcher::class)->dispatch(
            channel: 'teste.canal',
            recipient: '+244923000000',
            payload: ['corpo' => "Mensagem {$chave}"],
            idempotencyKey: $chave,
            maxAttempts: $maxAttempts,
            empresaId: $this->empresa->id,
        ));
    }

    private function processar(NotificationOutbox $notificacao): void
    {
        app(NotificationProcessor::class)->process((int) $notificacao->id, (int) $notificacao->empresa_id);
    }

    private function expirarLease(NotificationOutbox $notificacao): void
    {
        NotificationOutbox::withoutGlobalScopes()
            ->whereKey($notificacao->id)
            ->update(['locked_at' => now()->subMinutes(10)]);
    }

    /** @return Collection<int, NotificationAttempt> */
    private function tentativas(NotificationOutbox $notificacao)
    {
        return NotificationAttempt::withoutGlobalScopes()
            ->where('notification_outbox_id', $notificacao->id)
            ->orderBy('attempt_number')
            ->get();
    }
}

/** Canal sem fornecedor: aceita tudo, conta os envios e deixa o teste interferir a meio de cada um. */
final class CanalDeTeste implements NotificationChannel
{
    public int $envios = 0;

    /** @var (callable(NotificationOutbox, int): NotificationSendResult)|null */
    public $aoEnviar = null;

    public function identifier(): string
    {
        return 'teste.canal';
    }

    public function send(NotificationOutbox $notification): NotificationSendResult
    {
        $this->envios++;

        if ($this->aoEnviar !== null) {
            return ($this->aoEnviar)($notification, $this->envios);
        }

        return NotificationSendResult::accepted('teste', "msg-{$this->envios}");
    }
}
