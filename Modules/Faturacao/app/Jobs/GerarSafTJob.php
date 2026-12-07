<?php

namespace Modules\Faturacao\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Models\Empresa;
use Modules\Faturacao\Services\SafTExportService;
use Modules\Faturacao\Services\SafTPreValidacao;
use Modules\Faturacao\Services\SafTValidadorXsd;
use Throwable;

/**
 * Corre sempre em fila. ATENÇÃO: DB_QUEUE_RETRY_AFTER tem de ser MAIOR que
 * $timeout (ver .env.example), senão o job é reentregue enquanto ainda corre.
 *
 * "Job terminou" não é "ficheiro fiscalmente válido". Cada geração fica com um
 * estado (ficheiro .json em `meta/`):
 *   - validado_xsd              conforme ao XSD oficial → publicado
 *   - gerado_sem_validacao      XSD oficial ausente → diagnóstico em rejeitados/; nunca publicado
 *   - rejeitado_xsd             não conforme ao XSD → NÃO publicado (pasta rejeitados/)
 *   - rejeitado_regras_fiscais  falhou a pré-validação (lacunas, hash, totais, códigos
 *                               fiscais) → nem sequer é gerado; fica só o diagnóstico
 * A versão publicada anterior do mesmo período vai para historico/ em vez de
 * ser substituída.
 */
class GerarSafTJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public const ESTADO_VALIDADO = 'validado_xsd';

    public const ESTADO_SEM_VALIDACAO = 'gerado_sem_validacao';

    public const ESTADO_REJEITADO = 'rejeitado_xsd';

    public const ESTADO_REJEITADO_REGRAS = 'rejeitado_regras_fiscais';

    public int $timeout = 600;

    public int $tries = 1;

    public int $uniqueFor = 900;

    public function __construct(
        protected Empresa $empresa,
        protected string $dataInicio,
        protected string $dataFim,
    ) {}

    public function uniqueId(): string
    {
        return "saft:{$this->empresa->id}:{$this->dataInicio}:{$this->dataFim}";
    }

    public function handle(SafTExportService $safTExportService, SafTValidadorXsd $validador, ?SafTPreValidacao $regras = null): void
    {
        $regras ??= app(SafTPreValidacao::class);

        $inicio = Carbon::createFromFormat('Y-m-d', $this->dataInicio)->startOfDay();
        $fim = Carbon::createFromFormat('Y-m-d', $this->dataFim)->endOfDay();

        $errosRegras = $regras->validar($this->empresa, $inicio, $fim);

        if ($errosRegras !== []) {
            $this->registarRejeicaoPorRegras($inicio, $fim, $errosRegras);

            throw new \RuntimeException(
                'O SAF-T não foi gerado: '.count($errosRegras).' problema(s) de regras fiscais ou de coerência dos documentos (ver o .json em rejeitados/). Primeiro: '.$errosRegras[0]
            );
        }

        if (app()->isProduction() && ! $validador->referenciaAdotadaVerificada()) {
            $hashActual = $validador->sha256() ?? 'indisponível';
            throw new \RuntimeException(
                'SAF-T bloqueado: em produção é obrigatório o XSD 1.01_01 adoptado pelo projecto. SHA-256 carregado: '.$hashActual
            );
        }

        $xml = $safTExportService->gerar($this->empresa, $inicio, $fim);

        $erros = [];

        if ($validador->disponivel()) {
            $erros = $validador->validar($xml);
            $estado = $erros === [] ? self::ESTADO_VALIDADO : self::ESTADO_REJEITADO;
        } else {
            $estado = self::ESTADO_SEM_VALIDACAO;
        }

        // Um SAF-T sem validação XSD nunca é um artefacto publicável, nem em desenvolvimento.
        // A pasta principal é reservada a ficheiros efectivamente validados pelo esquema adoptado.
        $publicar = $estado === self::ESTADO_VALIDADO && $validador->referenciaAdotadaVerificada();

        $disco = Storage::disk('local');
        $dir = "faturacao/saft/{$this->empresa->id}";
        $nome = "SAFT_{$inicio->toDateString()}_{$fim->toDateString()}";
        $agora = now()->format('Ymd_His');

        if ($publicar) {
            // Guarda a versão anterior do mesmo período em vez de a substituir.
            $versoes = [
                ["{$dir}/{$nome}.xml", "{$dir}/historico/{$nome}_{$agora}.xml"],
                ["{$dir}/meta/{$nome}.json", "{$dir}/historico/{$nome}_{$agora}.json"],
            ];

            foreach ($versoes as [$de, $para]) {
                if ($disco->exists($de)) {
                    $disco->move($de, $para);
                }
            }

            $caminho = "{$dir}/{$nome}.xml";
            $caminhoMeta = "{$dir}/meta/{$nome}.json";
        } else {
            $caminho = "{$dir}/rejeitados/{$nome}_{$agora}.xml";
            $caminhoMeta = "{$dir}/rejeitados/{$nome}_{$agora}.json";
        }

        $disco->put($caminho, $xml);
        $disco->put($caminhoMeta, (string) json_encode([
            'empresa_id' => $this->empresa->id,
            'periodo' => ['inicio' => $inicio->toDateString(), 'fim' => $fim->toDateString()],
            'gerado_em' => now()->toIso8601String(),
            'estado' => $estado,
            'sha256' => hash('sha256', $xml),
            'tamanho_bytes' => strlen($xml),
            'software_validation_number' => (string) config('faturacao.saft_software_validation_number', '0'),
            'xsd' => $validador->disponivel() ? basename($validador->caminhoXsd()) : null,
            'xsd_sha256' => $validador->sha256(),
            'xsd_referencia_1_01_01_verificada' => $validador->referenciaAdotadaVerificada(),
            'erros' => $erros,
            'erros_regras' => [],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        Log::info('SAF-T (AO) gerado', [
            'empresa_id' => $this->empresa->id,
            'caminho' => $caminho,
            'estado' => $estado,
            'tamanho_bytes' => strlen($xml),
        ]);

        if ($estado === self::ESTADO_VALIDADO && ! $validador->referenciaAdotadaVerificada()) {
            throw new \RuntimeException(
                'O SAF-T passou no XSD indicado, mas o esquema não corresponde à referência 1.01_01 adoptada; o ficheiro ficou apenas para diagnóstico em '.$caminho.'.'
            );
        }

        if ($estado === self::ESTADO_REJEITADO) {
            throw new \RuntimeException(
                'O SAF-T gerado não é conforme ao XSD oficial ('.count($erros)." erro(s)); guardado em {$caminho} só para diagnóstico."
            );
        }

        if (! $publicar) {
            throw new \RuntimeException(
                "O SAF-T não foi publicado porque não foi validado pelo XSD oficial adoptado. Diagnóstico guardado em {$caminho}."
            );
        }
    }

    /** @param  list<string>  $erros */
    protected function registarRejeicaoPorRegras(Carbon $inicio, Carbon $fim, array $erros): void
    {
        $agora = now()->format('Ymd_His');
        $caminho = "faturacao/saft/{$this->empresa->id}/rejeitados/SAFT_{$inicio->toDateString()}_{$fim->toDateString()}_{$agora}.json";

        Storage::disk('local')->put($caminho, (string) json_encode([
            'empresa_id' => $this->empresa->id,
            'periodo' => ['inicio' => $inicio->toDateString(), 'fim' => $fim->toDateString()],
            'gerado_em' => now()->toIso8601String(),
            'estado' => self::ESTADO_REJEITADO_REGRAS,
            'erros_regras' => $erros,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        Log::warning('SAF-T (AO) não gerado: falhou a pré-validação fiscal', [
            'empresa_id' => $this->empresa->id,
            'periodo' => "{$inicio->toDateString()} a {$fim->toDateString()}",
            'erros' => count($erros),
            'diagnostico' => $caminho,
        ]);
    }

    public function failed(Throwable $e): void
    {
        Log::error('Falha ao gerar SAF-T (AO)', [
            'empresa_id' => $this->empresa->id,
            'periodo' => "{$this->dataInicio} a {$this->dataFim}",
            'erro_tipo' => $e::class,
        ]);
    }
}
