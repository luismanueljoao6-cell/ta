<?php

namespace Modules\Atelier\Support;

use Modules\Core\Services\RegistoEmpresaService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Catálogo e provisionamento aditivo das capacidades do Atelier por empresa.
 *
 * O provisionamento é idempotente e nunca substitui permissões existentes.
 */
final class PapeisAtelier
{
    public const PERMISSOES = [
        'atelier.pedidos.ver',
        'atelier.pedidos.gerir',
        'atelier.pedidos.estado',
        'atelier.pedidos.fotos.ver',
        'atelier.pedidos.fotos.gerir',
        'atelier.pedidos.financeiro',
        'atelier.provas.gerir',
        'atelier.medidas.ver',
        'atelier.medidas.gerir',
        'atelier.crm.gerir',
        'atelier.equipa.gerir',
        'atelier.perfil.gerir',
        'atelier.portfolio.gerir',
        'atelier.campanhas.gerir',
        'atelier.orcamentos.gerir',
    ];

    /** Supervisão operacional aprovada para o papel global Gestor. */
    public const PERMISSOES_GESTOR = [
        'atelier.pedidos.ver',
        'atelier.pedidos.gerir',
        'atelier.pedidos.estado',
        'atelier.pedidos.fotos.ver',
        'atelier.pedidos.fotos.gerir',
        'atelier.provas.gerir',
        'atelier.medidas.ver',
        'atelier.medidas.gerir',
        'atelier.crm.gerir',
        'atelier.equipa.gerir',
        'atelier.campanhas.gerir',
        'atelier.orcamentos.gerir',
    ];

    /** Execução quotidiana sem gestão da equipa nem configurações do módulo. */
    public const PERMISSOES_OPERADOR = [
        'atelier.pedidos.ver',
        'atelier.pedidos.gerir',
        'atelier.pedidos.estado',
        'atelier.pedidos.fotos.ver',
        'atelier.crm.gerir',
        'atelier.orcamentos.gerir',
    ];

    public const PERMISSOES_SECRETARIA = [
        'atelier.pedidos.ver',
        'atelier.pedidos.gerir',
        'atelier.pedidos.estado',
        'atelier.pedidos.fotos.ver',
        'atelier.pedidos.fotos.gerir',
        'atelier.pedidos.financeiro',
        'atelier.provas.gerir',
        'atelier.medidas.ver',
        'atelier.medidas.gerir',
        'atelier.crm.gerir',
        'atelier.orcamentos.gerir',
    ];

    public const PERMISSOES_COSTUREIRA = [
        'atelier.pedidos.ver',
        'atelier.pedidos.estado',
        'atelier.pedidos.fotos.ver',
        'atelier.medidas.ver',
    ];

    public static function provisionar(int $empresaId): void
    {
        $registrar = app(PermissionRegistrar::class);
        $equipaAnterior = $registrar->getPermissionsTeamId();

        try {
            $registrar->setPermissionsTeamId($empresaId);
            $registrar->forgetCachedPermissions();

            $permissoes = collect(self::PERMISSOES)
                ->map(fn (string $nome) => Permission::firstOrCreate([
                    'name' => $nome,
                    'guard_name' => 'web',
                ]));

            self::papel(RegistoEmpresaService::PAPEL_ADMINISTRADOR, $empresaId)->givePermissionTo($permissoes);
            self::papel(config('atelier.papel_secretaria'), $empresaId)->givePermissionTo(self::PERMISSOES_SECRETARIA);
            self::papel(config('atelier.papel_costureira'), $empresaId)->givePermissionTo(self::PERMISSOES_COSTUREIRA);
            self::papel('Gestor', $empresaId)->givePermissionTo(self::PERMISSOES_GESTOR);
            self::papel('Operador', $empresaId)->givePermissionTo(self::PERMISSOES_OPERADOR);
        } finally {
            $registrar->setPermissionsTeamId($equipaAnterior);
            $registrar->forgetCachedPermissions();
        }
    }

    private static function papel(string $nome, int $empresaId): Role
    {
        return Role::firstOrCreate([
            'name' => $nome,
            'guard_name' => 'web',
            'empresa_id' => $empresaId,
        ]);
    }
}
