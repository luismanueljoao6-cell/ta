<?php

namespace Modules\Subscricoes\Jobs;

use DomainException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Request;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Modules\Subscricoes\Exceptions\GatewayPagamentoException;
use Modules\Subscricoes\Models\WebhookEvento;
use Modules\Subscricoes\Services\Gateways\Contracts\GatewayPagamentoInterface;
use Modules\Subscricoes\Services\PagamentoService;
use RuntimeException;
use Throwable;

/**
 * O job transporta apenas o ID do evento. O payload, a referência e o valor
 * permanecem na inbox protegida e nunca são serializados na fila.
 */
class ProcessarPagamentoConfirmadoJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 5;

    public array $backoff = [10, 30, 60, 300, 900];

    public function __construct(public int $webhookEventoId) {}

    public function handle(
        PagamentoService $pagamentoService,
        GatewayPagamentoInterface $gateway,
    ): void {
        $evento = WebhookEvento::query()->find($this->webhookEventoId);

        if ($evento === null || in_array($evento->estado, [
            WebhookEvento::PROCESSADO,
            WebhookEvento::REJEITADO,
            WebhookEvento::ILEGIVEL,
            WebhookEvento::RESOLVIDO,
        ], true)) {
            return;
        }

        try {
            if ($evento->gateway !== $gateway->identificador()) {
                throw new DomainException('Gateway do evento não corresponde ao processador configurado.');
            }

            if ($evento->referencia_externa !== null && $evento->valor !== null) {
                // A entrada já foi validada e normalizada pelo controller antes
                // de ser guardada. A reconciliação usa esses campos protegidos.
                $referencia = trim((string) $evento->referencia_externa);
                $valor = (string) $evento->valor;
                $payload = json_decode((string) $evento->corpo_bruto, true) ?: [];
            } else {
                $pedido = Request::create('/', 'POST', [], [], [], [
                    'CONTENT_TYPE' => 'application/json',
                ], (string) $evento->corpo_bruto);

                $notificacao = $gateway->interpretarNotificacao($pedido);
                $referencia = trim((string) ($notificacao['referencia_externa'] ?? ''));
                $valor = isset($notificacao['valor']) ? (string) $notificacao['valor'] : '';
                $payload = $notificacao['payload'] ?? [];
            }

            if ($referencia === '' || $valor === '') {
                throw new GatewayPagamentoException('Notificação sem referência ou valor obrigatório.');
            }

            if ($evento->referencia_externa !== null
                && ! hash_equals((string) $evento->referencia_externa, $referencia)) {
                throw new DomainException('A referência interpretada diverge da referência guardada.');
            }

            if ($evento->valor !== null && ! hash_equals((string) $evento->valor, $valor)) {
                throw new DomainException('O valor interpretado diverge do valor guardado.');
            }

            $evento->forceFill([
                'referencia_externa' => $referencia,
                'valor' => $valor,
            ])->save();

            $pagamento = $pagamentoService->localizarPorReferencia($referencia);

            if ($pagamento->gateway !== $evento->gateway) {
                throw new DomainException('Gateway do pagamento não corresponde ao evento recebido.');
            }

            $pagamentoService->confirmar($pagamento, $payload, null, $valor);
            $this->atualizarEvento(WebhookEvento::PROCESSADO);
        } catch (GatewayPagamentoException $e) {
            Log::critical('Webhook não interpretável; requer revisão manual.', [
                'webhook_evento_id' => $evento->id,
                'erro_tipo' => class_basename($e),
            ]);

            $this->atualizarEvento(
                WebhookEvento::ILEGIVEL,
                'Notificação não interpretável; revisão manual necessária.'
            );

            return;
        } catch (DomainException $e) {
            Log::critical('Pagamento recebido rejeitado por regra de negócio.', [
                'webhook_evento_id' => $evento->id,
                'erro_tipo' => class_basename($e),
            ]);

            $this->atualizarEvento(
                WebhookEvento::REJEITADO,
                'Notificação rejeitada por regra de negócio; revisão manual necessária.'
            );

            return;
        } catch (Throwable $e) {
            Log::error('Processamento de webhook falhou; será aplicada nova tentativa.', [
                'webhook_evento_id' => $evento->id,
                'tentativa' => $this->attempts(),
                'erro_tipo' => class_basename($e),
            ]);

            $this->atualizarEvento(
                WebhookEvento::FALHADO,
                'Falha interna ao processar o pagamento.'
            );

            // Não anexar a exceção original: o Laravel serializa a exceção
            // em failed_jobs.exception quando esgotam as tentativas.
            throw new RuntimeException('Falha interna ao processar o pagamento.');
        }
    }

    public function failed(?Throwable $exception): void
    {
        try {
            WebhookEvento::query()
                ->whereKey($this->webhookEventoId)
                ->whereIn('estado', [WebhookEvento::RECEBIDO, WebhookEvento::FALHADO])
                ->update([
                    'estado' => WebhookEvento::FALHADO,
                    'motivo_falha' => 'Falha interna ao processar o pagamento.',
                ]);
        } catch (Throwable $inner) {
            Log::warning('Não foi possível atualizar o estado final do webhook.', [
                'webhook_evento_id' => $this->webhookEventoId,
                'erro_tipo' => class_basename($inner),
            ]);
        }
    }

    protected function atualizarEvento(string $estado, ?string $motivo = null): void
    {
        try {
            $dados = [
                'estado' => $estado,
                'motivo_falha' => $motivo,
            ];

            if (in_array($estado, [
                WebhookEvento::PROCESSADO,
                WebhookEvento::REJEITADO,
                WebhookEvento::ILEGIVEL,
            ], true)) {
                $dados['processado_em'] = now();
            }

            WebhookEvento::query()
                ->whereKey($this->webhookEventoId)
                ->increment('tentativas', 1, $dados);
        } catch (Throwable $e) {
            Log::warning('Não foi possível atualizar o estado do webhook.', [
                'webhook_evento_id' => $this->webhookEventoId,
                'erro_tipo' => class_basename($e),
            ]);
        }
    }
}
