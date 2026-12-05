<?php

namespace Modules\Subscricoes\Jobs;

use DomainException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Modules\Subscricoes\Models\WebhookEvento;
use Modules\Subscricoes\Services\PagamentoService;
use Throwable;

/**
 * O controller do webhook despacha este Job e responde 200 ao gateway de
 * imediato — o processamento em si corre em segundo plano.
 */
class ProcessarPagamentoConfirmadoJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 5;

    public array $backoff = [10, 30, 60, 300, 900];

    public function __construct(
        protected string $gatewayIdentificador,
        protected string $referenciaExterna,
        protected array $payloadBruto,
        protected ?string $valorRecebido = null,
        protected ?int $webhookEventoId = null,
    ) {}

    public function handle(PagamentoService $pagamentoService): void
    {
        try {
            $pagamento = $pagamentoService->localizarPorReferencia($this->referenciaExterna);

            // Uma referência válida não basta: o pagamento também tem de
            // pertencer ao gateway que autenticou e enviou esta notificação.
            if ($pagamento->gateway !== $this->gatewayIdentificador) {
                throw new DomainException(
                    "Gateway da notificação ({$this->gatewayIdentificador}) não corresponde ao gateway do pagamento {$pagamento->id} ({$pagamento->gateway})."
                );
            }

            // Via webhook o valor pago é obrigatório: sem ele não há como
            // verificar o pagamento (só a confirmação manual dispensa o valor).
            if ($this->valorRecebido === null || $this->valorRecebido === '') {
                throw new DomainException("Notificação do gateway sem valor pago (pagamento {$pagamento->id}): confirmar manualmente.");
            }

            $pagamentoService->confirmar($pagamento, $this->payloadBruto, null, $this->valorRecebido);

            $this->atualizarEvento(WebhookEvento::PROCESSADO);
        } catch (DomainException $e) {
            // Regra de negócio violada (ex.: valor pago inferior ao devido):
            // repetir não resolve — falha de vez e fica para revisão manual.
            Log::critical('Pagamento recebido rejeitado — requer revisão manual', [
                'gateway' => $this->gatewayIdentificador,
                'webhook_evento_id' => $this->webhookEventoId,
                'erro_tipo' => class_basename($e),
                'motivo' => 'validacao_negocio_rejeitada',
            ]);

            $this->atualizarEvento(WebhookEvento::REJEITADO, 'Notificação rejeitada por validação de negócio.');

            $this->fail($e);
        } catch (Throwable $e) {
            Log::error('ProcessarPagamentoConfirmadoJob falhou', [
                'gateway' => $this->gatewayIdentificador,
                'webhook_evento_id' => $this->webhookEventoId,
                'tentativa' => $this->attempts(),
                'erro_tipo' => class_basename($e),
            ]);

            $this->atualizarEvento(WebhookEvento::FALHADO, 'Falha interna ao processar a notificação de pagamento.');

            throw $e; // permite ao Laravel gerir novas tentativas / backoff
        }
    }

    /**
     * Estado final de um job esgotado. Só toca em eventos ainda "em aberto":
     * um evento já marcado como processado/rejeitado não deve ser sobrescrito.
     */
    public function failed(?Throwable $e): void
    {
        if ($this->webhookEventoId === null) {
            return;
        }

        try {
            WebhookEvento::query()
                ->whereKey($this->webhookEventoId)
                ->whereIn('estado', [WebhookEvento::RECEBIDO, WebhookEvento::FALHADO])
                ->update([
                    'estado' => WebhookEvento::FALHADO,
                    'motivo_falha' => 'Falha interna ao processar a notificação de pagamento.',
                ]);
        } catch (Throwable $inner) {
            Log::warning('Não foi possível atualizar o evento de webhook falhado', ['erro_tipo' => class_basename($inner)]);
        }
    }

    protected function atualizarEvento(string $estado, ?string $motivo = null): void
    {
        if ($this->webhookEventoId === null) {
            return;
        }

        try {
            $dados = [
                'estado' => $estado,
                'motivo_falha' => $motivo !== null ? mb_substr($motivo, 0, 1000) : null,
            ];

            if (in_array($estado, [WebhookEvento::PROCESSADO, WebhookEvento::REJEITADO], true)) {
                $dados['processado_em'] = now();
            }

            WebhookEvento::query()->whereKey($this->webhookEventoId)->increment('tentativas', 1, $dados);
        } catch (Throwable $e) {
            Log::warning('Não foi possível atualizar o evento de webhook', ['erro_tipo' => class_basename($e)]);
        }
    }
}
