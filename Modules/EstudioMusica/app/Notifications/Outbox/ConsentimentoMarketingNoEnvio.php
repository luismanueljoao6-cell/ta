<?php

namespace Modules\EstudioMusica\Notifications\Outbox;

use Modules\Core\Models\NotificationOutbox;
use Modules\Core\Notifications\DTO\NotificationSendResult;
use Modules\Core\Services\TenantManager;
use Modules\Faturacao\Models\Cliente;

/**
 * Revalida o consentimento promocional no worker, imediatamente antes do envio.
 * Notificações operacionais não são afetadas.
 */
final class ConsentimentoMarketingNoEnvio
{
    public const CODIGO = 'consent_revoked';

    public function __construct(private readonly TenantManager $tenants) {}

    public function recusaSe(NotificationOutbox $notificacao): ?NotificationSendResult
    {
        $payload = (array) $notificacao->payload;

        if (($payload['finalidade'] ?? null) !== 'marketing') {
            return null;
        }

        $clienteId = (int) ($payload['cliente_id'] ?? 0);
        $empresaId = (int) $notificacao->empresa_id;

        $temConsentimento = $clienteId > 0 && $empresaId > 0
            && $this->tenants->comEmpresa($empresaId, fn (): bool => Cliente::query()
                ->whereKey($clienteId)
                ->where('aceita_marketing', true)
                ->exists());

        if ($temConsentimento) {
            return null;
        }

        return NotificationSendResult::rejected(
            'estudiomusica',
            'Consentimento de marketing revogado ou inexistente no momento do envio.',
            self::CODIGO,
        );
    }
}
