<?php

namespace Modules\Core\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Models\User;

/**
 * Gestão de sessões web guardadas pelo driver database do Laravel.
 *
 * Os identificadores reais das sessões nunca são enviados ao browser:
 * cada linha recebe um token HMAC temporário, validado no servidor.
 */
class SessaoDispositivoService
{
    protected function tabelaDisponivel(): bool
    {
        if (config('session.driver') !== 'database') {
            return false;
        }

        $ligacao = config('session.connection');
        $tabela = config('session.table', 'sessions');

        return Schema::connection($ligacao)->hasTable($tabela);
    }

    protected function tabela()
    {
        return DB::connection(config('session.connection'))
            ->table(config('session.table', 'sessions'));
    }

    public function disponivel(): bool
    {
        return $this->tabelaDisponivel();
    }

    /**
     * @return Collection<int, array{id:string, atual:bool, ip:?string, agente:?string, ultima_atividade:Carbon}>
     */
    public function listar(User $utilizador, string $sessaoAtual): Collection
    {
        if (! $this->tabelaDisponivel()) {
            return collect();
        }

        $atividadeMinima = now()->subMinutes((int) config('session.lifetime', 120))->timestamp;

        return $this->tabela()
            ->where('user_id', $utilizador->id)
            ->where('last_activity', '>=', $atividadeMinima)
            ->orderByDesc('last_activity')
            ->get(['id', 'ip_address', 'user_agent', 'last_activity'])
            ->map(fn ($sessao) => [
                'id' => hash_hmac('sha256', $sessao->id, (string) config('app.key')),
                'atual' => hash_equals((string) $sessaoAtual, (string) $sessao->id),
                'ip' => $sessao->ip_address,
                'agente' => $sessao->user_agent,
                'ultima_atividade' => now()->setTimestamp((int) $sessao->last_activity),
            ]);
    }

    public function revogar(User $utilizador, string $token, string $sessaoAtual): bool
    {
        if (! $this->tabelaDisponivel()) {
            return false;
        }

        $atividadeMinima = now()->subMinutes((int) config('session.lifetime', 120))->timestamp;
        $sessoes = $this->tabela()
            ->where('user_id', $utilizador->id)
            ->where('last_activity', '>=', $atividadeMinima)
            ->get(['id']);

        foreach ($sessoes as $sessao) {
            $esperado = hash_hmac('sha256', $sessao->id, (string) config('app.key'));

            if (! hash_equals($esperado, $token)) {
                continue;
            }

            if (hash_equals((string) $sessaoAtual, (string) $sessao->id)) {
                return false;
            }

            return $this->tabela()
                ->where('user_id', $utilizador->id)
                ->where('id', $sessao->id)
                ->delete() > 0;
        }

        return false;
    }

    public function terminarOutras(User $utilizador, string $sessaoAtual): int
    {
        if (! $this->tabelaDisponivel()) {
            return 0;
        }

        return $this->tabela()
            ->where('user_id', $utilizador->id)
            ->where('id', '!=', $sessaoAtual)
            ->delete();
    }

    /**
     * Usado após reposição administrativa do 2FA. A sessão atual do alvo
     * também é removida; no pedido seguinte terá de autenticar novamente.
     */
    public function revogarTodas(User $utilizador): ?int
    {
        if (! $this->tabelaDisponivel()) {
            return null;
        }

        return $this->tabela()->where('user_id', $utilizador->id)->delete();
    }

    /**
     * Revoga as sessões web dos utilizadores de uma empresa eliminada.
     *
     * @param  array<int, int|string>  $utilizadorIds
     */
    public function revogarDeUtilizadores(array $utilizadorIds): int
    {
        if ($utilizadorIds === [] || ! $this->tabelaDisponivel()) {
            return 0;
        }

        return $this->tabela()->whereIn('user_id', $utilizadorIds)->delete();
    }
}
