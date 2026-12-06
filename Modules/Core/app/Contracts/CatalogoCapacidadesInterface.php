<?php

namespace Modules\Core\Contracts;

/**
 * Contrato de leitura do catálogo central de capacidades.
 * Cada módulo regista apenas as capacidades que lhe pertencem.
 */
interface CatalogoCapacidadesInterface
{
    /**
     * @return list<array{id: string, modulo: string, descricao: string, delegavel: bool, reservada: bool}>
     */
    public function todas(): array;

    /**
     * @return list<array{id: string, modulo: string, descricao: string, delegavel: bool, reservada: bool}>
     */
    public function doModulo(string $modulo): array;

    /**
     * @return array{id: string, modulo: string, descricao: string, delegavel: bool, reservada: bool}|null
     */
    public function encontrar(string $id): ?array;
}
