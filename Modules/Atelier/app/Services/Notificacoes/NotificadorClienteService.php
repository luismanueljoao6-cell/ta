<?php

namespace Modules\Atelier\Services\Notificacoes;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Modules\Atelier\Exceptions\NotificacaoException;
use Modules\Atelier\Notifications\ClienteAtelierNotification;
use Modules\Atelier\Services\Notificacoes\Contracts\CanalNotificacaoInterface;
use Modules\Atelier\Support\NumeroTelefone;
use Modules\Core\Models\NotificationOutbox;
use Modules\Core\Notifications\NotificationDispatcher;
use Modules\Faturacao\Models\Cliente;
use Throwable;

/**
 * Ponto único de disparo de notificações ao cliente (requisito C). Percorre
 * os canais ativos em config('atelier.canais_notificacao') — por omissão só
 * 'mail', que funciona de imediato; 'whatsapp'/'sms' só fazem algo quando
 * as credenciais em .env estiverem preenchidas (ver WhatsAppCanal/SmsCanal).
 * Falha num canal nunca impede os restantes — cada envio é isolado e só
 * regista um warning.
 *
 * Telefones: normalizados para o formato internacional (Angola, +244, por
 * omissão) antes de chegarem aos canais — ver Support\NumeroTelefone.
 */
class NotificadorClienteService
{
    public function notificar(
        Cliente $cliente,
        string $assunto,
        string $mensagem,
        ?string $linkAcao = null,
        ?string $textoAcao = null,
    ): void {
        if ($this->notificacoesBloqueadas($cliente)) {
            Log::warning('Atelier: notificações automáticas bloqueadas para cliente após eliminação de dados.', [
                'empresa_id' => $cliente->empresa_id,
                'cliente_id' => $cliente->id,
            ]);

            return;
        }

        foreach ((array) config('atelier.canais_notificacao') as $canal) {
            $canal = trim($canal);

            try {
                match ($canal) {
                    'mail' => $this->enviarMail($cliente, $assunto, $mensagem, $linkAcao, $textoAcao),
                    'whatsapp' => $this->enviarViaCanal(app(WhatsAppCanal::class), $cliente, $mensagem),
                    'sms' => $this->enviarViaCanal(app(SmsCanal::class), $cliente, $mensagem),
                    '' => null,
                    default => Log::warning("Atelier: canal de notificação desconhecido \"{$canal}\"."),
                };
            } catch (Throwable $e) {
                Log::warning('Atelier: falha ao notificar cliente por um canal', [
                    'canal' => $canal,
                    'cliente_id' => $cliente->id,
                    'erro_tipo' => $e::class,
                ]);
            }
        }
    }

    /**
     * Regista uma notificação na Outbox partilhada do Core.
     *
     * O destinatário e o canal são validados antes da criação; a chave de
     * idempotência impede que retries criem envios duplicados.
     */
    public function enfileirarViaOutbox(
        Cliente $cliente,
        string $canal,
        string $mensagem,
        string $chaveIdempotencia,
        array $contexto = [],
    ): NotificationOutbox {
        if (! in_array($canal, ['mail', 'whatsapp', 'sms'], true)) {
            throw NotificacaoException::naoConfigurado($canal);
        }

        if ($canal === 'mail') {
            $destino = trim((string) $cliente->email);

            if ($destino === '' || filter_var($destino, FILTER_VALIDATE_EMAIL) === false) {
                throw NotificacaoException::contactoEmFalta($canal);
            }
        } else {
            $destino = NumeroTelefone::internacional($cliente->telefone);

            if ($destino === null) {
                throw NotificacaoException::contactoEmFalta($canal);
            }
        }

        if (! $cliente->empresa_id) {
            throw new \RuntimeException('O cliente não está associado a uma empresa.');
        }

        return DB::transaction(function () use ($cliente, $canal, $destino, $contexto, $mensagem, $chaveIdempotencia): NotificationOutbox {
            // O lock serializa a emissão com a eliminação/reativação do cliente.
            $clienteAtual = DB::table('clientes')
                ->where('empresa_id', (int) $cliente->empresa_id)
                ->where('id', (int) $cliente->getKey())
                ->lockForUpdate()
                ->first();

            if (! $clienteAtual) {
                throw new \RuntimeException('Cliente não encontrado na empresa da notificação.');
            }

            $bloqueado = DB::table('atelier_notificacoes_bloqueios')
                ->where('empresa_id', (int) $cliente->empresa_id)
                ->where('cliente_id', (int) $cliente->getKey())
                ->exists();

            if ($bloqueado) {
                throw new \RuntimeException('Notificações do Atelier bloqueadas após eliminação de dados. É necessária reativação explícita.');
            }

            return app(NotificationDispatcher::class)->dispatch(
                channel: 'atelier.'.$canal,
                recipient: $destino,
                payload: array_merge($contexto, ['message' => $mensagem]),
                idempotencyKey: $chaveIdempotencia,
                empresaId: (int) $cliente->empresa_id,
            );
        });
    }

    /**
     * Variante para as Campanhas (requisito D): ao contrário de notificar(),
     * respeita SÓ o canal escolhido pelo administrador ao criar a campanha
     * (nunca dispara nos outros canais configurados) e NÃO engole a exceção
     * — DispararCampanhaJob precisa de saber se falhou para marcar o envio
     * como 'falhou' em atelier_campanha_envios, em vez de 'enviado'.
     *
     * @throws NotificacaoException
     */
    public function notificarViaCanalUnico(Cliente $cliente, string $canal, string $assunto, string $mensagem): void
    {
        if ($this->notificacoesBloqueadas($cliente)) {
            throw new \RuntimeException('Notificações do Atelier bloqueadas após eliminação de dados. É necessária reativação explícita.');
        }

        match ($canal) {
            'mail' => $this->enviarMailOuFalhar($cliente, $assunto, $mensagem),
            'whatsapp' => $this->enviarOuFalhar(app(WhatsAppCanal::class), $cliente, $mensagem),
            'sms' => $this->enviarOuFalhar(app(SmsCanal::class), $cliente, $mensagem),
            default => throw NotificacaoException::naoConfigurado($canal),
        };
    }

    private function notificacoesBloqueadas(Cliente $cliente): bool
    {
        if (! $cliente->empresa_id || ! $cliente->getKey()) {
            return true;
        }

        return DB::table('atelier_notificacoes_bloqueios')
            ->where('empresa_id', (int) $cliente->empresa_id)
            ->where('cliente_id', (int) $cliente->getKey())
            ->exists();
    }

    protected function enviarMailOuFalhar(Cliente $cliente, string $assunto, string $mensagem): void
    {
        if (! $cliente->email) {
            throw NotificacaoException::contactoEmFalta('mail');
        }

        // Campanhas precisam de saber se o transporte de e-mail aceitou
        // o envio antes de actualizar atelier_campanha_envios. A Notification
        // implementa ShouldQueue para os restantes fluxos; sendNow evita que
        // este caminho marque "enviado" apenas por ter colocado outro job na fila.
        Notification::sendNow(
            Notification::route('mail', $cliente->email),
            new ClienteAtelierNotification($assunto, $mensagem),
        );
    }

    protected function enviarOuFalhar(CanalNotificacaoInterface $canal, Cliente $cliente, string $mensagem): void
    {
        $destino = NumeroTelefone::internacional($cliente->telefone);

        if ($destino === null) {
            throw NotificacaoException::contactoEmFalta($canal->identificador());
        }

        $canal->enviar($destino, $mensagem);
    }

    protected function enviarMail(Cliente $cliente, string $assunto, string $mensagem, ?string $linkAcao, ?string $textoAcao): void
    {
        if (! $cliente->email) {
            return;
        }

        Notification::route('mail', $cliente->email)
            ->notify(new ClienteAtelierNotification($assunto, $mensagem, $linkAcao, $textoAcao));
    }

    protected function enviarViaCanal(CanalNotificacaoInterface $canal, Cliente $cliente, string $mensagem): void
    {
        $destino = NumeroTelefone::internacional($cliente->telefone);

        if ($destino === null) {
            return;
        }

        try {
            $canal->enviar($destino, $mensagem);
        } catch (NotificacaoException $e) {
            Log::warning('Atelier: falha ao notificar cliente', [
                'canal' => $canal->identificador(),
                'cliente_id' => $cliente->id,
                'erro_tipo' => $e::class,
            ]);
        }
    }
}
