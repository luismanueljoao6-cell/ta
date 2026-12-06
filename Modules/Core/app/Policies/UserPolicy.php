<?php

namespace Modules\Core\Policies;

use Modules\Core\Models\User;
use Modules\Core\Support\Acesso;
use Modules\Core\Support\PapeisCore;

final class UserPolicy
{
    public function viewAny(User $utilizador): bool
    {
        return $utilizador->empresa_id !== null
            && Acesso::pode($utilizador, PapeisCore::UTILIZADORES_VER);
    }

    public function changeRole(User $ator, User $alvo): bool
    {
        if ($ator->is($alvo)
            || $ator->empresa_id === null
            || (int) $ator->empresa_id !== (int) $alvo->empresa_id
            || ! Acesso::pode($ator, PapeisCore::UTILIZADORES_GERIR)) {
            return false;
        }

        return $ator->hasRole('Administrador')
            || (! $alvo->hasRole('Administrador') && ! $alvo->hasRole('Gestor'));
    }

    public function setActive(User $ator, User $alvo): bool
    {
        if ($ator->empresa_id === null
            || (int) $ator->empresa_id !== (int) $alvo->empresa_id
            || ! Acesso::pode($ator, PapeisCore::UTILIZADORES_GERIR)) {
            return false;
        }

        // Gestor só administra contas operacionais; nunca desativa Admin/Gestor.
        return $ator->hasRole('Administrador')
            || (! $alvo->hasRole('Administrador') && ! $alvo->hasRole('Gestor'));
    }

    public function resetTwoFactors(User $ator, User $alvo): bool
    {
        return $ator->isNot($alvo)
            && $ator->empresa_id !== null
            && (int) $ator->empresa_id === (int) $alvo->empresa_id
            && Acesso::pode($ator, PapeisCore::UTILIZADORES_2FA_REPOR);
    }
}
