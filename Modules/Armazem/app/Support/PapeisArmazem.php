<?php

namespace Modules\\Armazem\\Support;

use Modules\\Core\\Services\\RegistoEmpresaService;
use Spatie\\Permission\\Models\\Permission;
use Spatie\\Permission\\Models\\Role;
use Spatie\\Permission\\PermissionRegistrar;

final class PapeisArmazem
{
    public const PERMISSOES = [
        'armazem.ver',
        'armazem.gerir',
        'armazem.inventarios.ver',
        'armazem.inventarios.criar',
        'armazem.inventarios.contar',
        'armazem.inventarios.concluir',
        'armazem.inventarios.aprovar',
        'armazem.inventarios.rejeitar',
        'armazem.inventarios.cancelar',
        'armazem.transferencias.ver',
        'armazem.transferencias.criar',
        'armazem.transferencias.expedir',
        'armazem.transferencias.receber',
        'armazem.transferencias.cancelar',
        'armazem.stock.relatorios.ver',
        'armazem.stock.minimos.gerir',
    ];

    /**
     * Capacidades operacionais do Gestor. A configuração estrutural dos
     * armazéns continua reservada ao Administrador.
     */
    public const PERMISSOES_GESTOR = [
        'armazem.ver',
        'armazem.inventarios.ver',
        'armazem.inventarios.criar',
        'armazem.inventarios.contar',
        'armazem.inventarios.concluir',
        'armazem.inventarios.aprovar',
        'armazem.inventarios.rejeitar',
        'armazem.inventarios.cancelar',
        'armazem.transferencias.ver',
        'armazem.transferencias.criar',
        'armazem.transferencias.expedir',
        'armazem.transferencias.receber',
        'armazem.transferencias.cancelar',
        'armazem.stock.relatorios.ver',
        'armazem.stock.minimos.gerir',
    ];

    /**
     * Capacidades de execução quotidiana. O Operador pode preparar e
     * executar movimentos, mas não aprova, cancela nem configura armazéns.
     */
    public const PERMISSOES_OPERADOR = [
        'armazem.ver',
        'armazem.inventarios.ver',
        'armazem.inventarios.criar',
        'armazem.inventarios.contar',
        'armazem.inventarios.concluir',
        'armazem.transferencias.ver',
        'armazem.transferencias.criar',
        'armazem.transferencias.expedir',
        'armazem.transferencias.receber',
        'armazem.stock.relatorios.ver',
    ];

    public static function provisionar(int $empresaId): void
    {
        if (! class_exists(PermissionRegistrar::class)) {
            return;
        }

        $registrar = app(PermissionRegistrar::class);
        $equipaAnterior = $registrar->getPermissionsTeamId();

        try {
            $registrar->setPermissionsTeamId($empresaId);
            $registrar->forgetCachedPermissions();

            $permissoes = collect(self::PERMISSOES)->map(
                fn (string $nome) => Permission::firstOrCreate([
                    'name' => $nome,
                    'guard_name' => 'web',
                ])
            );

            $administrador = Role::firstOrCreate([
                'name' => RegistoEmpresaService::PAPEL_ADMINISTRADOR,
                'guard_name' => 'web',
                'empresa_id' => $empresaId,
            ]);
            $administrador->givePermissionTo($permissoes);

            // Os papéis operacionais são criados por empresa e provisionados
            // de forma aditiva, preservando eventuais permissões personalizadas.
            $gestor = Role::firstOrCreate([
                'name' => 'Gestor',
                'guard_name' => 'web',
                'empresa_id' => $empresaId,
            ]);
            $gestor->givePermissionTo(self::PERMISSOES_GESTOR);

            $operador = Role::firstOrCreate([
                'name' => 'Operador',
                'guard_name' => 'web',
                'empresa_id' => $empresaId,
            ]);
            $operador->givePermissionTo(self::PERMISSOES_OPERADOR);
        } finally {
            $registrar->setPermissionsTeamId($equipaAnterior);
            $registrar->forgetCachedPermissions();
        }
    }
}
