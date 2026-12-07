<?php

namespace Modules\Core\Contracts;

use Modules\Core\Exceptions\TenantNaoEncontradoException;

/**
 * Contrato público para saber qual é a empresa (tenant) do contexto atual.
 * Os módulos devem injetar ESTA interface em vez do TenantManager, que é o
 * mecanismo interno do Core (scopes, middleware, jobs).
 */
interface TenantContextInterface
{
    /** Id da empresa atual, ou null se não houver contexto de empresa. */
    public function id(): ?int;

    public function hasTenant(): bool;

    /**
     * Id da empresa atual; falha em segurança (fail-closed) se não existir.
     *
     * @throws TenantNaoEncontradoException
     */
    public function requireTenant(): int;

    /** Executa temporariamente no contexto da empresa indicada e repõe o contexto anterior. */
    public function comEmpresa(int $empresaId, callable $callback): mixed;

    /** Executa temporariamente sem tenant, em bypass explícito, e repõe o contexto anterior. */
    public function semTenant(callable $callback): mixed;

    /** Indica se os scopes de tenant estão em bypass. */
    public function emBypass(): bool;
}
