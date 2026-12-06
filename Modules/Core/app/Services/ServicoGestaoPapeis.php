<?php

namespace Modules\Core\Services;

use DomainException;
use Illuminate\Support\Facades\DB;
use Modules\Core\Contracts\AuditLoggerInterface;
use Modules\Core\Models\Empresa;
use Modules\Core\Models\User;
use Modules\Core\Support\PapeisCore;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Altera apenas o papel global de um utilizador, preservando os papéis
 * especializados dos módulos e protegendo a última conta Administrador.
 */
final class ServicoGestaoPapeis
{
    private const PAPEIS_GLOBAIS = ['Administrador', 'Gestor', 'Operador', 'Utilizador'];

    public function __construct(
        private readonly TenantManager $tenants,
        private readonly AuditLoggerInterface $auditoria,
    ) {}

    public function alterar(User $ator, User $alvo, string $novoPapel): void
    {
        $empresaId = (int) $ator->empresa_id;

        if ($empresaId < 1
            || (int) $alvo->empresa_id !== $empresaId
            || (int) $ator->id === (int) $alvo->id) {
            throw new DomainException('Só podes alterar o papel de outro utilizador da tua empresa.');
        }

        if (! in_array($novoPapel, self::PAPEIS_GLOBAIS, true)) {
            throw new DomainException('O papel indicado não é válido.');
        }

        $this->tenants->comEmpresa($empresaId, function () use ($ator, $alvo, $novoPapel, $empresaId): void {
            DB::transaction(function () use ($ator, $alvo, $novoPapel, $empresaId): void {
                Empresa::query()->lockForUpdate()->findOrFail($empresaId);

                $atorAtual = User::query()
                    ->where('empresa_id', $empresaId)
                    ->lockForUpdate()
                    ->findOrFail($ator->id);

                $alvoAtual = User::query()
                    ->where('empresa_id', $empresaId)
                    ->lockForUpdate()
                    ->findOrFail($alvo->id);

                if (! $atorAtual->ativo
                    || ! $atorAtual->can(PapeisCore::UTILIZADORES_GERIR)) {
                    throw new DomainException('A conta não tem autorização atual para gerir papéis.');
                }

                $atorAdministrador = $atorAtual->hasRole('Administrador');
                $alvoAdministrador = $alvoAtual->hasRole('Administrador');
                $alvoGestor = $alvoAtual->hasRole('Gestor');

                // Gestor só administra contas operacionais e não pode promover
                // ninguém a Gestor ou Administrador.
                if (! $atorAdministrador && ($alvoAdministrador || $alvoGestor
                    || in_array($novoPapel, ['Administrador', 'Gestor'], true))) {
                    throw new DomainException('Só um Administrador pode gerir ou promover contas privilegiadas.');
                }

                if ($alvoAtual->ativo && $alvoAdministrador && $novoPapel !== 'Administrador') {
                    $outrosAdministradoresAtivos = User::query()
                        ->where('empresa_id', $empresaId)
                        ->where('ativo', true)
                        ->whereKeyNot($alvoAtual->id)
                        ->get()
                        ->filter(fn (User $utilizador): bool => $utilizador->hasRole('Administrador'))
                        ->count();

                    if ($outrosAdministradoresAtivos < 1) {
                        throw new DomainException('A empresa tem de manter pelo menos um Administrador ativo.');
                    }
                }

                $papelNovo = Role::query()
                    ->where('empresa_id', $empresaId)
                    ->where('guard_name', 'web')
                    ->where('name', $novoPapel)
                    ->first();

                if ($papelNovo === null && $novoPapel === 'Utilizador') {
                    $papelNovo = Role::firstOrCreate([
                        'empresa_id' => $empresaId,
                        'guard_name' => 'web',
                        'name' => 'Utilizador',
                    ]);
                }

                if ($papelNovo === null) {
                    throw new DomainException('O papel ainda não está provisionado nesta empresa.');
                }

                $papeisAnteriores = $alvoAtual->getRoleNames()->values()->all();
                $papeisGlobaisAnteriores = collect($papeisAnteriores)
                    ->filter(fn (string $nome): bool => in_array($nome, self::PAPEIS_GLOBAIS, true))
                    ->values()
                    ->all();
                $papelGlobalAnterior = $papeisGlobaisAnteriores[0] ?? null;

                // Corrige também estados legados com mais de um papel global.
                if (count($papeisGlobaisAnteriores) === 1 && $papelGlobalAnterior === $novoPapel) {
                    return;
                }

                // Não usar syncRoles(): isso apagaria Costureira, Receção,
                // Engenheiro e outros papéis especializados do módulo.
                foreach (self::PAPEIS_GLOBAIS as $nome) {
                    $papelGlobal = Role::query()
                        ->where('empresa_id', $empresaId)
                        ->where('guard_name', 'web')
                        ->where('name', $nome)
                        ->first();

                    if ($papelGlobal !== null && $alvoAtual->hasRole($papelGlobal)) {
                        $alvoAtual->removeRole($papelGlobal);
                    }
                }

                $alvoAtual->assignRole($papelNovo);
                $alvoAtual->unsetRelation('roles');
                $alvoAtual->unsetRelation('permissions');

                app(PermissionRegistrar::class)->forgetCachedPermissions();

                $this->auditoria->record(
                    'utilizador.papel.alterado',
                    [
                        'empresa_id' => $empresaId,
                        'utilizador_id' => $alvoAtual->id,
                        'papeis_anteriores' => $papeisAnteriores,
                        'papel_global_anterior' => $papelGlobalAnterior,
                        'papel_global_novo' => $novoPapel,
                        'alterado_por_id' => $atorAtual->id,
                    ],
                    $alvoAtual,
                    $atorAtual,
                    'autorizacao',
                );
            });
        });
    }
}
