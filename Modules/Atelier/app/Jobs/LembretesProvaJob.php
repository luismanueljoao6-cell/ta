<?php

namespace Modules\Atelier\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Atelier\Models\Prova;
use Modules\Atelier\Services\Notificacoes\NotificadorClienteService;
use Modules\Core\Services\TenantManager;
use Throwable;

/**
 * Descobre globalmente apenas IDs de provas e empresas. A criação das
 * notificações é feita no tenant da prova e usa a Outbox idempotente do Core.
 * O lembrete só fica marcado como enviado quando a Outbox confirma aceitação.
 */
class LembretesProvaJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $timeout = 900;

    public function handle(TenantManager $tenantManager, NotificadorClienteService $notificador): void
    {
        $agora = now();
        $limite = $agora->copy()->addHours((int) config('atelier.lembrete_prova_horas_antes'));

        DB::table('atelier_provas')
            ->select(['empresa_id', 'id'])
            ->whereIn('estado', ['agendada', 'confirmada', 'reagendada'])
            ->whereNull('lembrete_enviado_em')
            ->whereBetween('data_hora_agendada', [$agora, $limite])
            // chunkById mantém o cursor estável mesmo quando outro worker
            // marca lembretes como enviados e remove linhas deste conjunto.
            ->orderBy('id')
            ->chunkById(500, function ($registos) use ($tenantManager, $notificador): void {
                foreach ($registos as $registo) {
                    $empresaId = (int) $registo->empresa_id;
                    $provaId = (int) $registo->id;

                    try {
                        $tenantManager->comEmpresa($empresaId, function () use (
                            $empresaId,
                            $provaId,
                            $notificador,
                        ): void {
                            $prova = Prova::query()
                                ->where('empresa_id', $empresaId)
                                ->with(['pedido.cliente', 'pedido.empresa'])
                                ->find($provaId);

                            $pedido = $prova?->pedido;
                            $empresa = $pedido?->empresa;
                            $cliente = $pedido?->cliente;

                            if (
                                ! $prova
                                || ! $pedido
                                || ! $cliente
                                || ! $empresa
                                || (int) $pedido->empresa_id !== $empresaId
                                || (int) $prova->empresa_id !== $empresaId
                                || $pedido->estaFinalizado()
                                || ! $empresa->temAcesso()
                                || ! $empresa->temServico('atelier')
                                || ! $prova->precisaDeLembrete()
                            ) {
                                return;
                            }

                            $agendamento = $prova->data_hora_agendada->format('Y-m-d H:i:s');
                            $chave = 'atelier-prova-'.$prova->id.'-lembrete-'.$prova->data_hora_agendada->format('YmdHis');
                            $assunto = "Lembrete: {$prova->tipoRotulo()} — {$empresa->nome_comercial}";
                            $mensagem = "Lembramos que tem a {$prova->tipoRotulo()} da sua peça agendada para ".
                                $prova->data_hora_agendada->format('d/m/Y \\à\\s H:i').'.';

                            foreach ((array) config('atelier.canais_notificacao') as $canal) {
                                $canal = trim((string) $canal);

                                if (! in_array($canal, ['mail', 'whatsapp', 'sms'], true)) {
                                    continue;
                                }

                                try {
                                    $notificador->enfileirarViaOutbox(
                                        $cliente,
                                        $canal,
                                        $mensagem,
                                        $chave,
                                        [
                                            'purpose' => 'atelier_prova_lembrete',
                                            'cliente_id' => $cliente->id,
                                            'prova_id' => $prova->id,
                                            'agendamento' => $agendamento,
                                            'subject' => $assunto,
                                        ],
                                    );
                                } catch (Throwable $e) {
                                    Log::warning('Atelier: não foi possível registar o lembrete na Outbox', [
                                        'empresa_id' => $empresaId,
                                        'prova_id' => $provaId,
                                        'canal' => $canal,
                                        'erro_tipo' => $e::class,
                                    ]);
                                }
                            }
                        });
                    } catch (Throwable $e) {
                        Log::error('Atelier: falha ao preparar lembrete de prova', [
                            'empresa_id' => $empresaId,
                            'prova_id' => $provaId,
                            'erro_tipo' => $e::class,
                        ]);
                    }
                }
            }, 'id');
    }
}
