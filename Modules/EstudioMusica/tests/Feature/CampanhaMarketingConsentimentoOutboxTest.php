<?php

namespace Modules\EstudioMusica\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\NotificationOutbox;
use Modules\Core\Services\TenantManager;
use Modules\EstudioMusica\Notifications\Outbox\ConsentimentoMarketingNoEnvio;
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

        $cliente = Cliente::create([
            'empresa_id' => $admin->empresa_id,
            'nome' => 'Artista',
            'email' => 'artista@example.test',
            'aceita_marketing' => true,
        ]);

        $outbox = $this->outbox((int) $admin->empresa_id, (int) $cliente->id);

        $cliente->update(['aceita_marketing' => false]);

        $resultado = app(ConsentimentoMarketingNoEnvio::class)->recusaSe($outbox);

        $this->assertNotNull($resultado);
        $this->assertFalse($resultado->accepted);
        $this->assertSame('consent_revoked', $resultado->errorCode);
    }

    public function test_consentimento_atual_valido_permita_o_envio(): void
    {
        $admin = $this->registarEstudio('510000902');
        $this->noTenantDe($admin);

        $cliente = Cliente::create([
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

        $cliente = Cliente::create([
            'empresa_id' => $empresaA->empresa_id,
            'nome' => 'Artista de A',
            'email' => 'artista@example.test',
            'aceita_marketing' => true,
        ]);

        $resultado = app(ConsentimentoMarketingNoEnvio::class)->recusaSe(
            $this->outbox((int) $empresaB->empresa_id, (int) $cliente->id),
        );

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
