<?php

namespace Modules\EstudioMusica\Console\Commands;

use Illuminate\Console\Command;
use Modules\EstudioMusica\Services\CampanhaMarketingReconciliador;

class ReconciliarCampanhasMarketingCommand extends Command
{
    protected $signature = 'estudiomusica:campanhas-reconciliar {--limite=200 : Máximo de envios por execução}';

    protected $description = 'Reconcilia os estados das campanhas de marketing com a Outbox do Core.';

    public function handle(CampanhaMarketingReconciliador $reconciliador): int
    {
        $total = $reconciliador->reconciliar((int) $this->option('limite'));
        $this->info("Envios de campanhas reconciliados: {$total}");

        return self::SUCCESS;
    }
}
