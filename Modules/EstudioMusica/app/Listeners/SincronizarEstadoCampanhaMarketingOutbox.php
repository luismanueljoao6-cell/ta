<?php

namespace Modules\EstudioMusica\Listeners;

use Illuminate\Support\Facades\DB;
use Modules\Core\Events\NotificationStateChanged;
use Modules\Core\Models\NotificationOutbox;
use Modules\Core\Services\TenantManager;
use Modules\EstudioMusica\Models\CampanhaEnviadaCanal;

class SincronizarEstadoCampanhaMarketingOutbox
{
    public function __construct(private readonly TenantManager $tenants) {}

    public function handle(NotificationStateChanged $event): void
    {
        $estado = match ($event->status) {
            NotificationOutbox::STATUS_ACCEPTED,
            NotificationOutbox::STATUS_DELIVERED,
            NotificationOutbox::STATUS_READ => CampanhaEnviadaCanal::ESTADO_ACEITE,
            NotificationOutbox::STATUS_FAILED,
            NotificationOutbox::STATUS_DEAD_LETTER => CampanhaEnviadaCanal::ESTADO_FALHOU,
            NotificationOutbox::STATUS_UNKNOWN_RESULT => CampanhaEnviadaCanal::ESTADO_INCERTO,
            NotificationOutbox::STATUS_CANCELLED => CampanhaEnviadaCanal::ESTADO_CANCELADO,
            default => null,
        };

        if ($estado === null) {
            return;
        }

        $this->tenants->comEmpresa($event->empresaId, function () use ($event, $estado): void {
            DB::transaction(function () use ($event, $estado): void {
                $outbox = NotificationOutbox::query()
                    ->whereKey($event->notificationId)
                    ->where('empresa_id', $event->empresaId)
                    ->whereIn('channel', ['estudio.email', 'estudio.telefone'])
                    ->first();

                if (! $outbox || $outbox->status !== $event->status) {
                    return;
                }

                $canal = CampanhaEnviadaCanal::query()
                    ->where('notification_outbox_id', $event->notificationId)
                    ->lockForUpdate()
                    ->first();

                if (! $canal) {
                    return;
                }

                if ($canal->estado === CampanhaEnviadaCanal::ESTADO_ACEITE) {
                    return;
                }

                $canal->update([
                    'estado' => $estado,
                    'erro' => $estado === CampanhaEnviadaCanal::ESTADO_FALHOU
                        ? ($outbox->last_error ?: 'O fornecedor não aceitou a mensagem.')
                        : ($estado === CampanhaEnviadaCanal::ESTADO_INCERTO
                            ? 'Resultado desconhecido; não reenviar automaticamente.'
                            : null),
                    'concluida_em' => in_array($estado, [
                        CampanhaEnviadaCanal::ESTADO_ACEITE,
                        CampanhaEnviadaCanal::ESTADO_FALHOU,
                        CampanhaEnviadaCanal::ESTADO_INCERTO,
                        CampanhaEnviadaCanal::ESTADO_CANCELADO,
                    ], true) ? now() : null,
                ]);

                $campanha = $canal->campanhaEnviada()->lockForUpdate()->first();
                if (! $campanha) {
                    return;
                }

                $estados = $campanha->canais()->pluck('estado');
                if ($estados->contains(CampanhaEnviadaCanal::ESTADO_PENDENTE)) {
                    $campanha->update(['estado' => 'pendente']);

                    return;
                }

                $temIncerto = $estados->contains(CampanhaEnviadaCanal::ESTADO_INCERTO);
                $temAceite = $estados->contains(CampanhaEnviadaCanal::ESTADO_ACEITE);
                $temFalha = $estados->contains(CampanhaEnviadaCanal::ESTADO_FALHOU)
                    || $estados->contains(CampanhaEnviadaCanal::ESTADO_CANCELADO);

                $campanha->update([
                    'estado' => $temIncerto ? 'incerto' : ($temFalha && $temAceite
                        ? 'parcial' : ($temFalha ? 'falhou' : 'aceite')),
                    'concluida_em' => $temIncerto ? null : now(),
                ]);
            }, 3);
        });
    }
}
