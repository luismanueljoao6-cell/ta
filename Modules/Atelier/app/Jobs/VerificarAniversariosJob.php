<?php

namespace Modules\Atelier\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Atelier\Services\CrmService;
use Modules\Atelier\Services\Notificacoes\NotificadorClienteService;
use Modules\Atelier\Services\PortalLinkService;
use Modules\Core\Models\Empresa;
use Modules\Core\Services\TenantManager;
use Throwable;

/**
 * Descobre globalmente apenas IDs de empresas e executa cada operação no
 * tenant correspondente. Os envios de aniversário são marketing e usam a
 * Outbox idempotente, com validação de consentimento também no envio efetivo.
 */
class VerificarAniversariosJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $timeout = 900;

    public function handle(
        TenantManager $tenantManager,
        CrmService $crmService,
        NotificadorClienteService $notificador,
        PortalLinkService $linkService,
    ): void {
        DB::table('empresas')
            ->select('id')
            ->orderBy('id')
            ->chunkById(200, function ($empresas) use ($tenantManager, $crmService, $notificador, $linkService): void {
                foreach ($empresas as $registo) {
                    $empresaId = (int) $registo->id;

                    try {
                        $tenantManager->comEmpresa($empresaId, function () use (
                            $empresaId,
                            $crmService,
                            $notificador,
                            $linkService,
                        ): void {
                            $empresa = Empresa::query()->find($empresaId);

                            if (! $empresa || ! $empresa->temAcesso() || ! $empresa->temServico('atelier')) {
                                return;
                            }

                            foreach ($crmService->aniversariantesHoje($empresaId) as $cliente) {
                                $chave = 'atelier-aniversario-'.$empresaId.'-'.$cliente->id.'-'.now()->format('Ymd');
                                $linkCancelar = $linkService->gerarLinkCancelarMarketing($cliente);
                                $assunto = "Feliz Aniversário! — {$empresa->nome_comercial}";
                                $mensagem = "Hoje é um dia especial! A equipa do {$empresa->nome_comercial} deseja-lhe um feliz aniversário."
                                    ."\n\nPara deixar de receber estas mensagens: ".$linkCancelar;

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
                                            $chave.'-'.$canal,
                                            [
                                                'finalidade' => 'marketing',
                                                'cliente_id' => $cliente->id,
                                                'subject' => $assunto,
                                                'link_action' => $linkCancelar,
                                                'link_label' => 'Deixar de receber mensagens',
                                            ],
                                        );
                                    } catch (Throwable $e) {
                                        Log::warning('Atelier: não foi possível registar aniversário na Outbox', [
                                            'empresa_id' => $empresaId,
                                            'cliente_id' => $cliente->id,
                                            'canal' => $canal,
                                            'erro_tipo' => $e::class,
                                        ]);
                                    }
                                }
                            }
                        });
                    } catch (Throwable $e) {
                        Log::error('Atelier: falha ao processar aniversários da empresa', [
                            'empresa_id' => $empresaId,
                            'erro_tipo' => $e::class,
                        ]);
                    }
                }
            });
    }
}
