<?php

namespace Modules\EstudioMusica\Notifications\Outbox;

use InvalidArgumentException;
use Modules\Core\Models\NotificationOutbox;
use Modules\Core\Notifications\Contracts\NotificationChannel;
use Modules\Core\Notifications\DTO\NotificationSendResult;
use Modules\Core\Notifications\Exceptions\ResultadoIndeterminadoException;
use Modules\EstudioMusica\Notifications\Channels\Contracts\CanalSmsInterface;
use Modules\EstudioMusica\Notifications\Channels\Contracts\CanalWhatsAppInterface;
use Modules\EstudioMusica\Support\TransferenciaInternacional;
use Throwable;

/**
 * Transporte telefónico da campanha: só usa SMS depois de uma rejeição
 * explícita do WhatsApp. Qualquer exceção fica indeterminada e não faz fallback.
 */
final class EstudioTelefoneOutboxChannel implements NotificationChannel
{
    public function __construct(
        private readonly CanalWhatsAppInterface $whatsapp,
        private readonly CanalSmsInterface $sms,
    ) {}

    public function identifier(): string
    {
        return 'estudio.telefone';
    }

    public function send(NotificationOutbox $notification): NotificationSendResult
    {
        if (($recusa = app(ConsentimentoMarketingNoEnvio::class)->recusaSe($notification)) !== null) {
            return $recusa;
        }

        $message = $notification->payload['message'] ?? null;
        $telefone = trim((string) $notification->recipient);

        if ($telefone === '' || ! is_string($message) || trim($message) === '') {
            throw new InvalidArgumentException('Destinatário e payload.message são obrigatórios para o canal telefónico.');
        }

        $whatsappPermitido = TransferenciaInternacional::permitida($this->whatsapp);
        $smsPermitido = TransferenciaInternacional::permitida($this->sms);

        if (! $whatsappPermitido && ! $smsPermitido) {
            return NotificationSendResult::rejected(
                'estudiomusica',
                'Envio telefónico bloqueado: falta autorização para transferência internacional.',
                'apd_transfer_not_authorized',
            );
        }

        if ($whatsappPermitido) {
            try {
                if ($this->whatsapp->enviar($telefone, $message)) {
                    return NotificationSendResult::accepted($this->whatsapp->identificador());
                }
            } catch (Throwable $exception) {
                // Uma exceção pode ocorrer depois de o fornecedor aceitar.
                // Não tenta SMS nem permite retry automático.
                throw new ResultadoIndeterminadoException(
                    'Resultado do WhatsApp indeterminado; fallback para SMS bloqueado para evitar duplicação.',
                    0,
                    $exception,
                );
            }
        }

        if (! $smsPermitido) {
            return NotificationSendResult::rejected(
                $this->whatsapp->identificador(),
                'WhatsApp recusou explicitamente a mensagem e SMS não está autorizado.',
                'channel_rejected',
            );
        }

        try {
            if (! $this->sms->enviar($telefone, $message)) {
                return NotificationSendResult::rejected(
                    $this->sms->identificador(),
                    'WhatsApp recusou explicitamente e SMS também recusou a mensagem.',
                    'channel_rejected',
                );
            }
        } catch (Throwable $exception) {
            throw new ResultadoIndeterminadoException(
                'Resultado do SMS indeterminado; não será repetido automaticamente.',
                0,
                $exception,
            );
        }

        return NotificationSendResult::accepted($this->sms->identificador());
    }
}
