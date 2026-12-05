<?php

namespace Modules\Atelier\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Limpeza controlada dos originais públicos das fotografias antigas.
 *
 * A execução normal é apenas diagnóstico. A remoção exige --confirmar,
 * depois de backup, inventário e janela de manutenção no ambiente-alvo.
 */
class LimparFotosLegadasCommand extends Command
{
    protected $signature = 'atelier:fotos-legadas-limpar {--confirmar : Autoriza a quarentena e remoção dos originais públicos após validação integral}';

    protected $description = 'Valida e, mediante confirmação explícita, retira fotografias legadas da área pública do Atelier.';

    public function handle(): int
    {
        $privado = Storage::disk('local');
        $publico = Storage::disk('public');
        $destinosPorOrigem = [];

        try {
            DB::table('atelier_pedido_fotos as fotos')
                ->join('atelier_pedidos as pedidos', 'pedidos.id', '=', 'fotos.pedido_id')
                ->select(['fotos.id as foto_id', 'fotos.caminho', 'pedidos.empresa_id'])
                ->orderBy('fotos.id')
                ->chunkById(100, function ($fotos) use (&$destinosPorOrigem): void {
                    foreach ($fotos as $foto) {
                        $caminho = (string) $foto->caminho;
                        $prefixo = 'atelier/empresas/'.(int) $foto->empresa_id.'/pedidos/';

                        if (str_starts_with($caminho, 'atelier/pedidos/')) {
                            throw new RuntimeException('A foto '.$foto->foto_id.' ainda aponta para o caminho público legado; conclua primeiro o isolamento.');
                        }

                        if (! str_starts_with($caminho, $prefixo)) {
                            continue;
                        }

                        $origem = substr($caminho, strlen($prefixo));

                        if (! str_starts_with($origem, 'atelier/pedidos/')) {
                            continue;
                        }

                        $this->validarCaminho($origem);
                        $destinosPorOrigem[$origem][] = $caminho;
                    }
                }, 'fotos.id', 'foto_id');

            $remocoes = [];
            foreach ($destinosPorOrigem as $origem => $destinos) {
                if (DB::table('atelier_pedido_fotos')->where('caminho', $origem)->exists()) {
                    throw new RuntimeException('Ainda existem referências por migrar para '.$origem.'.');
                }

                foreach (array_unique($destinos) as $destino) {
                    if (! $privado->exists($destino)) {
                        throw new RuntimeException('A cópia privada '.$destino.' não existe.');
                    }

                    $checksumDestino = $this->checksum($privado, $destino);
                    foreach ([$privado, $publico] as $disco) {
                        if ($disco->exists($origem) && $this->checksum($disco, $origem) !== $checksumDestino) {
                            throw new RuntimeException('Checksum divergente entre '.$origem.' e '.$destino.'.');
                        }
                    }
                }

                $remocoes[] = $origem;
            }

            $quarentenas = [];
            foreach ($publico->allFiles('atelier/pedidos') as $origem) {
                // Uma origem já associada a destinos privados será removida
                // pelo bloco de referências; não a duplicar na quarentena.
                if (in_array($origem, $remocoes, true)) {
                    continue;
                }

                $this->validarCaminho($origem);

                if (DB::table('atelier_pedido_fotos')->where('caminho', $origem)->exists()) {
                    throw new RuntimeException('O ficheiro público '.$origem.' ainda tem referências legadas.');
                }

                $destino = 'atelier/legado-sem-referencia/'.$origem;
                $checksum = $this->checksum($publico, $origem);
                if ($privado->exists($destino) && $this->checksum($privado, $destino) !== $checksum) {
                    throw new RuntimeException('A quarentena existente de '.$origem.' tem checksum divergente.');
                }

                $quarentenas[] = ['origem' => $origem, 'destino' => $destino, 'checksum' => $checksum];
            }
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->table(
            ['Verificação', 'Quantidade'],
            [
                ['Originais associados validados', count($remocoes)],
                ['Ficheiros sem referência a colocar em quarentena', count($quarentenas)],
                ['Cópias privadas/checksums', 'válidos'],
            ],
        );

        if (! $this->option('confirmar')) {
            $this->warn('Simulação concluída: nenhum ficheiro foi alterado.');
            $this->line('Após backup restaurável, inventário e janela de manutenção, repita com --confirmar.');

            return self::SUCCESS;
        }

        try {
            foreach ($quarentenas as $item) {
                if (! $privado->exists($item['destino'])) {
                    $stream = $publico->readStream($item['origem']);
                    if (! is_resource($stream)) {
                        throw new RuntimeException('Não foi possível ler '.$item['origem'].'.');
                    }

                    try {
                        $gravado = $privado->writeStream($item['destino'], $stream);
                    } finally {
                        fclose($stream);
                    }

                    if (! $gravado || ! $privado->exists($item['destino'])) {
                        throw new RuntimeException('Não foi possível preservar '.$item['origem'].' em quarentena.');
                    }
                }

                if ($this->checksum($privado, $item['destino']) !== $item['checksum']) {
                    throw new RuntimeException('A cópia de quarentena de '.$item['origem'].' não corresponde ao original.');
                }
            }

            // Só começar a remover depois de todas as quarentenas estarem validadas.
            foreach ($remocoes as $origem) {
                foreach ([$privado, $publico] as $disco) {
                    if ($disco->exists($origem) && ! $disco->delete($origem)) {
                        throw new RuntimeException('Não foi possível remover '.$origem.'.');
                    }
                }
            }

            foreach ($quarentenas as $item) {
                if ($publico->exists($item['origem']) && ! $publico->delete($item['origem'])) {
                    throw new RuntimeException('Não foi possível retirar '.$item['origem'].' da área pública.');
                }
            }
        } catch (\Throwable $e) {
            Log::error('Atelier: limpeza controlada de fotografias legadas interrompida.', [
                'erro_tipo' => $e::class,
                'originais_validados' => count($remocoes),
                'ficheiros_quarentena' => count($quarentenas),
            ]);
            $this->error('A limpeza foi interrompida por uma falha técnica. Consulta o registo de segurança.');

            return self::FAILURE;
        }

        Log::warning('Atelier: limpeza de fotografias legadas executada com confirmação explícita.', [
            'originais_removidos' => count($remocoes),
            'ficheiros_quarentena' => count($quarentenas),
        ]);
        $this->info('Limpeza concluída. Os ficheiros sem referência foram preservados em quarentena privada.');

        return self::SUCCESS;
    }

    private function validarCaminho(string $caminho): void
    {
        if (
            ! str_starts_with($caminho, 'atelier/pedidos/')
            || $caminho === 'atelier/pedidos/'
            || str_starts_with($caminho, '/')
            || preg_match('#(^|/)\.\.(/|$)#', $caminho) === 1
        ) {
            throw new RuntimeException('Foi encontrado um caminho público legado inválido.');
        }
    }

    private function checksum($disco, string $caminho): string
    {
        $stream = $disco->readStream($caminho);
        if (! is_resource($stream)) {
            throw new RuntimeException('Não foi possível ler '.$caminho.' para validar o checksum.');
        }

        try {
            $contexto = hash_init('sha256');
            hash_update_stream($contexto, $stream);

            return hash_final($contexto);
        } finally {
            fclose($stream);
        }
    }
}
