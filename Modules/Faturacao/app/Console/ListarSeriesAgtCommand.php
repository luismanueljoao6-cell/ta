<?php

namespace Modules\\Faturacao\\Console;

use Illuminate\\Console\\Command;
use Modules\\Core\\Models\\Empresa;
use Modules\\Faturacao\\Exceptions\\AgtException;
use Modules\\Faturacao\\Services\\AgtSerieService;
use Throwable;

/**
 * Consulta as séries oficiais na AGT e reconcilia as que já existem localmente.
 */
class ListarSeriesAgtCommand extends Command
{
    protected $signature = 'faturacao:agt-listar-series
        {empresa : ID da empresa}
        {--codigo= : Código da série}
        {--ano= : Ano da série}
        {--estado= : Estado AGT (A, U ou F)}
        {--tipo= : Tipo de documento}
        {--estabelecimento= : Código do estabelecimento (por omissão, SEDE)}';

    protected $description = 'Consulta e reconcilia as séries oficiais da AGT sem criar séries locais';

    public function handle(AgtSerieService $servico): int
    {
        $empresa = Empresa::query()->find((int) $this->argument('empresa'));

        if (! $empresa) {
            $this->error('Empresa inexistente.');

            return self::FAILURE;
        }

        $filtros = [
            'establishmentNumber' => $this->option('estabelecimento') ?: config('faturacao.agt.estabelecimento_padrao', 'SEDE'),
        ];

        foreach ([
            'codigo' => 'seriesCode',
            'ano' => 'seriesYear',
            'estado' => 'seriesStatus',
            'tipo' => 'documentType',
        ] as $opcao => $campo) {
            $valor = $this->option($opcao);
            if ($valor !== null && $valor !== '') {
                $filtros[$campo] = $opcao === 'ano' ? (int) $valor : strtoupper((string) $valor);
            }
        }

        try {
            $resultado = $servico->listar($empresa, $filtros);
        } catch (AgtException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            $this->error('Falha ao consultar as séries na AGT: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info("Séries devolvidas pela AGT: {$resultado['consultadas']}.");
        $this->info("Séries locais reconciliadas: {$resultado['reconciliadas']}.");
        $this->line("Séries sem correspondência local: {$resultado['desconhecidas']}.");
        $this->line("Respostas obsoletas ignoradas: {$resultado['obsoletas']}.");

        return self::SUCCESS;
    }
}
