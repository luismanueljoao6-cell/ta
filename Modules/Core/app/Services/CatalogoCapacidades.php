<?php

namespace Modules\Core\Services;

use InvalidArgumentException;
use LogicException;
use Modules\Core\Contracts\CatalogoCapacidadesInterface;

/**
 * Registo central, extensível e somente de leitura das capacidades dos módulos.
 *
 * Não decide autorização nem substitui Policies, Gates ou middlewares.
 * A classificação aqui registada serve de metadado para a futura interface
 * e para a política central de delegação.
 */
final class CatalogoCapacidades implements CatalogoCapacidadesInterface
{
    /** @var array<string, array{id: string, modulo: string, descricao: string, delegavel: bool, reservada: bool}> */
    private array $capacidades = [];

    /**
     * @param  array<string, array{descricao: string, delegavel: bool, reservada: bool}>  $capacidades
     */
    public function registar(string $modulo, array $capacidades): void
    {
        if (preg_match('/^[a-z][a-z0-9_-]*$/', $modulo) !== 1) {
            throw new InvalidArgumentException('O identificador do módulo é inválido.');
        }

        $novas = [];

        foreach ($capacidades as $id => $dados) {
            if (! is_string($id) || preg_match('/^'.preg_quote($modulo, '/').'\\.[a-z0-9][a-z0-9._-]*$/', $id) !== 1) {
                throw new InvalidArgumentException("O identificador da capacidade [{$id}] é inválido para o módulo [{$modulo}].");
            }

            if (isset($this->capacidades[$id])) {
                throw new LogicException("A capacidade [{$id}] já foi registada.");
            }

            if (! is_array($dados)
                || ! array_key_exists('descricao', $dados)
                || ! array_key_exists('delegavel', $dados)
                || ! array_key_exists('reservada', $dados)
                || ! is_string($dados['descricao'])
                || trim($dados['descricao']) === ''
                || ! is_bool($dados['delegavel'])
                || ! is_bool($dados['reservada'])) {
                throw new InvalidArgumentException("Os metadados da capacidade [{$id}] são inválidos.");
            }

            if ($dados['delegavel'] && $dados['reservada']) {
                throw new InvalidArgumentException("A capacidade [{$id}] não pode ser delegável e reservada simultaneamente.");
            }

            $novas[$id] = [
                'id' => $id,
                'modulo' => $modulo,
                'descricao' => trim($dados['descricao']),
                'delegavel' => $dados['delegavel'],
                'reservada' => $dados['reservada'],
            ];
        }

        // Só altera o catálogo depois de validar o lote inteiro.
        $this->capacidades = array_merge($this->capacidades, $novas);
    }

    public function todas(): array
    {
        $resultado = array_values($this->capacidades);
        usort($resultado, fn (array $a, array $b): int => [$a['modulo'], $a['id']] <=> [$b['modulo'], $b['id']]);

        return $resultado;
    }

    public function doModulo(string $modulo): array
    {
        return array_values(array_filter(
            $this->todas(),
            fn (array $capacidade): bool => $capacidade['modulo'] === $modulo,
        ));
    }

    public function encontrar(string $id): ?array
    {
        return $this->capacidades[$id] ?? null;
    }
}
