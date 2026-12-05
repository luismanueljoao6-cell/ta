<?php

namespace Modules\EstudioMusica\Services;

use Illuminate\Support\Facades\DB;
use Modules\Core\Events\NotificationStateChanged;
use Modules\Core\Models\NotificationOutbox;
use Modules\EstudioMusica\Listeners\SincronizarEstadoCampanhaMarketingOutbox;
use Modules\EstudioMusica\Models\CampanhaEnviadaCanal;

class CampanhaMarketingReconciliador
{
    public function __construct(private readonly SincronizarEstadoCampanhaMarketingOutbox $listener) {}

    public function reconciliar(int $limite = 200): int
    {
        $estadosTerminais = [
            NotificationOutbox::STATUS_ACCEPTED,
            NotificationOutbox::STATUS_DELIVERED,
            NotificationOutbox::STATUS_READ,
            NotificationOutbox::STATUS_FAILED,
            NotificationOutbox::STATUS_DEAD_LETTER,
            NotificationOutbox::STATUS_UNKNOWN_RESULT,
            NotificationOutbox::STATUS_CANCELLED,
        ];

        $ids = DB::table('campanhas_enviadas_canais as canais')
            ->join('campanhas_enviadas as campanhas', 'campanhas.id', '=', 'canais.campanha_enviada_id')
            ->join('notification_outbox as outbox', 'outbox.id', '=', 'canais.notification_outbox_id')
            ->where(function ($query) use ($estadosTerminais): void {
                $query->where(function ($query) use ($estadosTerminais): void {
                    $query->where('canais.estado', CampanhaEnviadaCanal::ESTADO_PENDENTE)
                        ->whereIn('outbox.status', $estadosTerminais);
                })->orWhere(function ($query): void {
                    $query->where('canais.estado', CampanhaEnviadaCanal::ESTADO_INCERTO)
                        ->whereIn('outbox.status', [
                            NotificationOutbox::STATUS_ACCEPTED,
                            NotificationOutbox::STATUS_DELIVERED,
                            NotificationOutbox::STATUS_READ,
                            NotificationOutbox::STATUS_FAILED,
                            NotificationOutbox::STATUS_DEAD_LETTER,
                            NotificationOutbox::STATUS_CANCELLED,
                        ]);
                })->orWhere(function ($query): void {
                    $query->where('canais.estado', CampanhaEnviadaCanal::ESTADO_FALHOU)
                        ->whereIn('outbox.status', [
                            NotificationOutbox::STATUS_ACCEPTED,
                            NotificationOutbox::STATUS_DELIVERED,
                            NotificationOutbox::STATUS_READ,
                            NotificationOutbox::STATUS_UNKNOWN_RESULT,
                            NotificationOutbox::STATUS_CANCELLED,
                        ]);
                })->orWhere(function ($query): void {
                    $query->where('canais.estado', CampanhaEnviadaCanal::ESTADO_CANCELADO)
                        ->whereIn('outbox.status', [
                            NotificationOutbox::STATUS_ACCEPTED,
                            NotificationOutbox::STATUS_DELIVERED,
                            NotificationOutbox::STATUS_READ,
                            NotificationOutbox::STATUS_FAILED,
                            NotificationOutbox::STATUS_DEAD_LETTER,
                            NotificationOutbox::STATUS_UNKNOWN_RESULT,
                        ]);
                });
            })
            ->orderBy('canais.id')
            ->limit(max(1, min(1000, $limite)))
            ->get(['canais.notification_outbox_id', 'canais.estado as estado_atual', 'campanhas.empresa_id']);

        $reconciliados = 0;

        foreach ($ids as $item) {
            $outbox = NotificationOutbox::withoutGlobalScopes()
                ->whereKey($item->notification_outbox_id)
                ->where('empresa_id', $item->empresa_id)
                ->first();

            if (! $outbox) {
                continue;
            }

            $estadoOutbox = match ($outbox->status) {
                NotificationOutbox::STATUS_ACCEPTED,
                NotificationOutbox::STATUS_DELIVERED,
                NotificationOutbox::STATUS_READ => CampanhaEnviadaCanal::ESTADO_ACEITE,
                NotificationOutbox::STATUS_FAILED,
                NotificationOutbox::STATUS_DEAD_LETTER => CampanhaEnviadaCanal::ESTADO_FALHOU,
                NotificationOutbox::STATUS_UNKNOWN_RESULT => CampanhaEnviadaCanal::ESTADO_INCERTO,
                NotificationOutbox::STATUS_CANCELLED => CampanhaEnviadaCanal::ESTADO_CANCELADO,
                default => null,
            };

            if ($estadoOutbox === null || $estadoOutbox === $item->estado_atual) {
                continue;
            }

            $this->listener->handle(new NotificationStateChanged(
                (int) $outbox->id,
                (int) $item->empresa_id,
                (string) $outbox->status,
            ));
            $reconciliados++;
        }

        return $reconciliados;
    }
}
