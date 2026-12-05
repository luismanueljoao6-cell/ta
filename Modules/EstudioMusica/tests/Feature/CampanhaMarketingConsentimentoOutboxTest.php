<?php

namespace Modules\EstudioMusica\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Modules\Core\Events\NotificationStateChanged;
use Modules\Core\Models\NotificationOutbox;
use Modules\Core\Services\TenantManager;
use Modules\EstudioMusica\Listeners\SincronizarEstadoCampanhaMarketingOutbox;
use Modules\EstudioMusica\Models\CampanhaEnviada;
use Modules\EstudioMusica\Models\CampanhaEnviadaCanal;
use Modules\EstudioMusica\Notifications\Outbox\ConsentimentoMarketingNoEnvio;
use Modules\EstudioMusica\Notifications\Outbox\EstudioEmailOutboxChannel;
use Modules\EstudioMusica\Services\CampanhaMarketingService;
use Modules\EstudioMusica\Services\CampanhaMarketingReconciliador;
use Modules\EstudioMusica\Tests\Support\ComEstudioAutenticado;
use Modules\Faturacao\Models\Cliente;
use Tests\TestCase;

require_once __DIR__.'/../Support/ComEstudioAutenticado.php';

class CampanhaMarketingConsentimentoOutboxTest extends TestCase
{
    use ComEstudioAutenticado;
    use RefreshDatabase;

    public function test_consentimento_revogado_depois_de_enfileirar_bloqueia_o_envio(): void
    {
        $admin = $this->registarEstudio('510000901');
        $this->noTenantDe($admin);

        $cliente = $this->criarCliente([
            'empresa_id' => $admin->empresa_id,
            'nome' => 'Artista',
            'email' => 'artista@example.test',
            'aceita_marketing' => true,
        ]);

        $outbox = $this->outbox((int) $admin->empresa_id, (int) $cliente->id);

        $cliente->forceFill(['aceita_marketing' => false])->save();

        $resultado = app(ConsentimentoMarketingNoEnvio::class)->recusaSe($outbox);

        $this->assertNotNull($resultado);
        $this->assertFalse($resultado->accepted);
        $this->assertSame('consent_revoked', $resultado->errorCode);
    }

    public function test_consentimento_atual_valido_permita_o_envio(): void
    {
        $admin = $this->registarEstudio('510000902');
        $this->noTenantDe($admin);

        $cliente = $this->criarCliente([
            'empresa_id' => $admin->empresa_id,
            'nome' => 'Artista',
            'email' => 'artista@example.test',
            'aceita_marketing' => true,
        ]);

        $resultado = app(ConsentimentoMarketingNoEnvio::class)->recusaSe(
            $this->outbox((int) $admin->empresa_id, (int) $cliente->id),
        );

        $this->assertNull($resultado);
    }

    public function test_consentimento_de_outra_empresa_nao_autoriza_o_envio(): void
    {
        $empresaA = $this->registarEstudio('510000903');
        $empresaB = $this->registarEstudio('510000904');
        $this->noTenantDe($empresaA);

        $cliente = $this->criarCliente([
            'empresa_id' => $empresaA->empresa_id,
            'nome' => 'Artista de A',
            'email' => 'artista@example.test',
            'aceita_marketing' => true,
        ]);

        $outbox = app(TenantManager::class)->comEmpresa(
            (int) $empresaB->empresa_id,
            fn () => $this->outbox((int) $empresaB->empresa_id, (int) $cliente->id),
        );

        $resultado = app(ConsentimentoMarketingNoEnvio::class)->recusaSe($outbox);

        $this->assertNotNull($resultado);
        $this->assertSame('consent_revoked', $resultado->errorCode);
    }

    public function test_notificacao_operacional_nao_exige_consentimento_de_marketing(): void
    {
        $admin = $this->registarEstudio('510000905');
        $this->noTenantDe($admin);

        $resultado = app(ConsentimentoMarketingNoEnvio::class)->recusaSe(
            $this->outbox((int) $admin->empresa_id, null, ['message' => 'Atualização do projeto']),
        );

        $this->assertNull($resultado);
    }

    public function test_marketing_sem_cliente_identificado_e_bloqueado(): void
    {
        $admin = $this->registarEstudio('510000906');
        $this->noTenantDe($admin);

        $resultado = app(ConsentimentoMarketingNoEnvio::class)->recusaSe(
            $this->outbox((int) $admin->empresa_id, null, [
                'message' => 'Campanha',
                'finalidade' => 'marketing',
            ]),
        );

        $this->assertNotNull($resultado);
        $this->assertSame('consent_revoked', $resultado->errorCode);
    }

    public function test_campanha_regista_o_dispatch_por_canal_sem_assumir_entrega(): void
    {
        Queue::fake();
        config(['estudiomusica.exigir_autorizacao_apd' => true]);

        $admin = $this->registarEstudio('510000907');
        $this->noTenantDe($admin);

        $this->criarCliente([
            'empresa_id' => $admin->empresa_id,
            'nome' => 'Artista com email',
            'email' => 'artista@example.test',
            'aceita_marketing' => true,
        ]);

        $total = app(CampanhaMarketingService::class)->enviarCampanhaGenerica(
            'campanha-teste',
            'Novidades',
            'Temos novidades para ti.',
        );

        $this->assertSame(1, $total);
        $campanha = CampanhaEnviada::query()->firstOrFail();
        $this->assertSame('pendente', $campanha->estado);
        $this->assertSame(1, $campanha->canais()->count());

        $canal = CampanhaEnviadaCanal::query()->firstOrFail();
        $this->assertSame('estudio.email', $canal->canal);
        $this->assertSame('pendente', $canal->estado);
        $this->assertNotNull($canal->notification_outbox_id);

        $outbox = NotificationOutbox::query()->findOrFail($canal->notification_outbox_id);
        $this->assertSame('marketing', $outbox->payload['finalidade']);
        $this->assertSame('pending', $outbox->status);
    }

    public function test_adaptador_de_email_bloqueia_consentimento_revogado_antes_de_contactar_o_fornecedor(): void
    {
        $admin = $this->registarEstudio('510000908');
        $this->noTenantDe($admin);

        $cliente = $this->criarCliente([
            'empresa_id' => $admin->empresa_id,
            'nome' => 'Artista',
            'email' => 'artista@example.test',
            'aceita_marketing' => true,
        ]);

        $outbox = $this->outbox((int) $admin->empresa_id, (int) $cliente->id, [
            'subject' => 'Campanha',
            'message' => 'Mensagem',
        ]);
        $cliente->forceFill(['aceita_marketing' => false])->save();

        $this->assertFalse((bool) $cliente->fresh()->aceita_marketing);
        $this->assertSame('marketing', $outbox->fresh()->payload['finalidade']);
        $this->assertNotNull(app(ConsentimentoMarketingNoEnvio::class)->recusaSe($outbox));
        Mail::shouldReceive('raw')->never();

        $resultado = app(EstudioEmailOutboxChannel::class)->send($outbox);

        $this->assertFalse($resultado->accepted);
        $this->assertSame('consent_revoked', $resultado->errorCode);
    }

    public function test_evento_da_outbox_atualiza_estado_do_canal_e_da_campanha(): void
    {
        $admin = $this->registarEstudio('510000909');
        $this->noTenantDe($admin);

        $cliente = $this->criarCliente([
            'empresa_id' => $admin->empresa_id,
            'nome' => 'Artista',
            'email' => 'artista@example.test',
            'aceita_marketing' => true,
        ]);

        $campanha = CampanhaEnviada::create([
            'empresa_id' => $admin->empresa_id,
            'cliente_id' => $cliente->id,
            'tipo' => 'data_comemorativa',
            'referencia' => 'evento-2026',
            'enviada_em' => now(),
            'estado' => 'pendente',
        ]);

        $outbox = $this->outbox((int) $admin->empresa_id, (int) $cliente->id, [
            'subject' => 'Campanha',
            'message' => 'Mensagem',
        ]);
        $canal = CampanhaEnviadaCanal::create([
            'campanha_enviada_id' => $campanha->id,
            'canal' => 'estudio.email',
            'notification_outbox_id' => $outbox->id,
            'estado' => 'pendente',
        ]);

        $outbox->update(['status' => NotificationOutbox::STATUS_ACCEPTED]);

        app(SincronizarEstadoCampanhaMarketingOutbox::class)->handle(
            new NotificationStateChanged(
                (int) $outbox->id,
                (int) $admin->empresa_id,
                NotificationOutbox::STATUS_ACCEPTED,
            ),
        );

        $this->assertSame('aceite', $canal->fresh()->estado);
        $this->assertSame('aceite', $campanha->fresh()->estado);
        $this->assertNotNull($campanha->fresh()->concluida_em);
    }


    public function test_reconciliacao_atualiza_campanha_apos_resolucao_manual_de_resultado_incerto(): void
    {
        $admin = $this->registarEstudio('510000910');
        $this->noTenantDe($admin);

        $cliente = $this->criarCliente([
            'empresa_id' => $admin->empresa_id,
            'nome' => 'Artista',
            'email' => 'artista@example.test',
            'aceita_marketing' => true,
        ]);

        $campanha = CampanhaEnviada::create([
            'empresa_id' => $admin->empresa_id,
            'cliente_id' => $cliente->id,
            'tipo' => 'data_comemorativa',
            'referencia' => 'reconciliacao-2026',
            'enviada_em' => now(),
            'estado' => 'pendente',
        ]);

        $outbox = $this->outbox((int) $admin->empresa_id, (int) $cliente->id);
        $canal = CampanhaEnviadaCanal::create([
            'campanha_enviada_id' => $campanha->id,
            'canal' => 'estudio.email',
            'notification_outbox_id' => $outbox->id,
            'estado' => 'pendente',
        ]);

        $outbox->update(['status' => NotificationOutbox::STATUS_UNKNOWN_RESULT]);
        app(SincronizarEstadoCampanhaMarketingOutbox::class)->handle(
            new NotificationStateChanged((int) $outbox->id, (int) $admin->empresa_id, NotificationOutbox::STATUS_UNKNOWN_RESULT),
        );
        $this->assertSame('incerto', $canal->fresh()->estado);

        // Uma resolução manual confirma a aceitação, mesmo que o evento se perca.
        $outbox->update(['status' => NotificationOutbox::STATUS_ACCEPTED]);

        $total = app(CampanhaMarketingReconciliador::class)->reconciliar();

        $this->assertSame(1, $total);
        $this->assertSame('aceite', $canal->fresh()->estado);
        $this->assertSame('aceite', $campanha->fresh()->estado);
    }

    private function criarCliente(array $dados): Cliente
    {
        $cliente = (new Cliente)->forceFill($dados);
        $cliente->save();

        return $cliente;
    }

    private function outbox(int $empresaId, ?int $clienteId, array $payload = ['message' => 'Campanha']): NotificationOutbox
    {
        if ($clienteId !== null) {
            $payload['finalidade'] = 'marketing';
            $payload['cliente_id'] = $clienteId;
        }

        return NotificationOutbox::withoutGlobalScopes()->create([
            'empresa_id' => $empresaId,
            'idempotency_key' => 'estudio-consentimento-'.uniqid('', true),
            'channel' => 'estudio.email',
            'recipient' => 'artista@example.test',
            'payload' => $payload,
            'status' => NotificationOutbox::STATUS_PENDING,
            'max_attempts' => 5,
            'available_at' => now(),
        ]);
    }
}
