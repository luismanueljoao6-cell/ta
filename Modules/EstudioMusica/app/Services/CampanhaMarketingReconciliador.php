<?php

namespace Modules\EstudioMusica\Services;

use Illuminate\Support\Facades\DB;
use Modules\Core\Events\NotificationStateChanged;
use Modules\Core\Models\NotificationOutbox;
use Modules\EstudioMusica\Listeners\SincronizarEstadoCampanhaMarketingOutbox;

class CampanhaMarketingReconciliador
{
    public function __construct(private readonly SincronizarEstadoCampanhaMarketingOutbox $listener) {}

    public function reconciliar(int $limite = 200): int
    {
        $ids = DB::table('campanhas_enviadas_canais as canais')
            ->join('campanhas_enviadas as campanhas', 'campanhas.id', '=', 'canais.campanha_enviada_id')
            ->where('canais.estado', 'pendente')
            ->whereNotNull('canais.notification_outbox_id')
            ->orderBy('canais.id')
            ->limit(max(1, min(1000, $limite)))
            ->get(['canais.notification_outbox_id', 'campanhas.empresa_id']);

        $reconciliados = 0;

        foreach ($ids as $item) {
            $outbox = NotificationOutbox::withoutGlobalScopes()
                ->whereKey($item->notification_outbox_id)
                ->where('empresa_id', $item->empresa_id)
                ->first();

            if (! $outbox || in_array($outbox->status, [
                NotificationOutbox::STATUS_PENDING,
                NotificationOutbox::STATUS_PROCESSING,
                NotificationOutbox::STATUS_RETRY_SCHEDULED,
            ], true)) {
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
