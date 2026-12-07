<?php

namespace Modules\Faturacao\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Modules\Faturacao\Services\AgtSubmissaoService;

/**
 * Despacha imediatamente o envio dos documentos pendentes de uma empresa
 * depois do commit da emissão. O comando agendado continua como mecanismo
 * de recuperação para filas/worker temporariamente indisponíveis.
 */
class EnviarSubmissoesAgtJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 90;

    public int $uniqueFor = 120;

    public function __construct(public readonly int $empresaId) {}

    public function uniqueId(): string
    {
        return 'agt-enviar-empresa:'.$this->empresaId;
    }

    public function handle(AgtSubmissaoService $submissoes): void
    {
        $resultado = $submissoes->enviarPendentes($this->empresaId);

        if ($resultado['erros'] > 0 || $resultado['rejeitados'] > 0) {
            Log::warning('Envio imediato de documentos à AGT terminou com ocorrências', [
                'empresa_id' => $this->empresaId,
                ...$resultado,
            ]);
        }
    }
}
