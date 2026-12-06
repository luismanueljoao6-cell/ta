<?php

namespace Modules\Core\Services;

use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Modules\Core\Contracts\AuditLoggerInterface;
use Modules\Core\Contracts\LimitesDaEmpresa;
use Modules\Core\Models\Convite;
use Modules\Core\Models\Empresa;
use Modules\Core\Models\User;
use Modules\Core\Notifications\ConviteDeUtilizador;
use Modules\Core\Support\PapeisCore;
use Spatie\Permission\Models\Role;

/**
 * Convites de utilizador por e-mail. O token em claro só existe no e-mail;
 * na BD fica o hash. Cada operação define o contexto da empresa por si
 * (comEmpresa/semTenant), por isso funciona em HTTP, jobs e comandos.
 */
class ConviteService
{
    public const MENSAGEM_INVALIDO = 'Este convite é inválido ou expirou. Pede um novo ao administrador da empresa.';

    public const MENSAGEM_EMAIL_INDISPONIVEL = 'Não é possível emitir um convite para este endereço.';

    public function __construct(
        protected TenantManager $tenants,
        protected LimitesDaEmpresa $limites,
        protected AuditLoggerInterface $auditoria,
    ) {}

    /**
     * Emite (ou reemite) um convite. Convidar o mesmo e-mail outra vez
     * revoga o convite pendente anterior: nunca há dois pendentes.
     * Revalida no próprio serviço a permissão de convidar; só Administrador
     * pode emitir convites para os papéis Gestor ou Administrador.
     */
    public function convidar(
        User $admin,
        string $email,
        ?string $nome,
        bool $administrador,
        ?string $papel = null,
    ): Convite {
        $email = mb_strtolower(trim($email));
        $token = Str::random(64);
        $validadeDias = (int) config('core.convites.validade_dias', 7);
        $papel ??= $administrador ? 'Administrador' : 'Utilizador';

        if (! in_array($papel, ['Administrador', 'Gestor', 'Operador', 'Utilizador'], true)) {
            throw new DomainException('O papel indicado para o convite não é válido.');
        }

        if ($administrador && $papel !== 'Administrador') {
            throw new DomainException('Os dados do convite não podem combinar papéis diferentes.');
        }

        $administrador = $papel === 'Administrador';

        if ($admin->empresa_id === null || ! $admin->ativo) {
            throw new DomainException('A conta não está autorizada a emitir convites.');
        }

        $convite = $this->tenants->comEmpresa((int) $admin->empresa_id, function () use ($admin, $email, $nome, $administrador, $papel, $token, $validadeDias) {
            // O serviço é uma fronteira de segurança própria: não confia apenas
            // na Policy/controller que o chamou.
            if (! $admin->ativo || ! $admin->can(PapeisCore::UTILIZADORES_CONVIDAR)) {
                throw new DomainException('A conta não tem autorização para emitir convites.');
            }

            // Só Administrador promove para Gestor ou Administrador. Gestor
            // pode convidar apenas perfis operacionais.
            if (in_array($papel, ['Administrador', 'Gestor'], true) && ! $admin->hasRole('Administrador')) {
                throw new DomainException('Só um Administrador pode convidar Gestores ou Administradores.');
            }

            if (in_array($papel, ['Gestor', 'Operador'], true)
                && ! Role::query()
                    ->where('name', $papel)
                    ->where('guard_name', 'web')
                    ->where('empresa_id', $admin->empresa_id)
                    ->exists()) {
                throw new DomainException('Os papéis operacionais ainda não foram provisionados nesta empresa. Sincroniza as permissões do Core.');
            }

            return DB::transaction(function () use ($admin, $email, $nome, $administrador, $papel, $token, $validadeDias) {
                // O bloqueio da empresa serializa alterações de autorização e
                // convites; reler o ator dentro da transação torna revogações imediatas.
                $empresa = Empresa::query()->lockForUpdate()->findOrFail($admin->empresa_id);
                $adminAtual = User::query()
                    ->where('empresa_id', $empresa->id)
                    ->lockForUpdate()
                    ->findOrFail($admin->id);

                if (! $adminAtual->ativo || ! $adminAtual->can(PapeisCore::UTILIZADORES_CONVIDAR)) {
                    throw new DomainException('A conta não tem autorização atual para emitir convites.');
                }

                if (in_array($papel, ['Administrador', 'Gestor'], true) && ! $adminAtual->hasRole('Administrador')) {
                    throw new DomainException('Só um Administrador pode convidar Gestores ou Administradores.');
                }

                // A pesquisa é global e sem distinção de maiúsculas/minúsculas.
                // A resposta não confirma se o endereço pertence a outra empresa.
                if (User::query()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
                    throw new DomainException(self::MENSAGEM_EMAIL_INDISPONIVEL);
                }

                // Se a validação a seguir falhar, a transação desfaz esta revogação.
                Convite::query()->where('email', $email)->pendentes()->update(['revogado_em' => now()]);

                $limite = $this->limites->limite($empresa, 'max_utilizadores');

                if ($limite !== null && $this->lugaresOcupados($empresa) >= $limite) {
                    throw new DomainException(
                        "O plano atual permite no máximo {$limite} utilizador(es) ativo(s), contando convites pendentes. "
                        .'Revoga um convite, desativa alguém ou passa para um plano superior.'
                    );
                }

                $convite = Convite::create([
                    'empresa_id' => $empresa->id,
                    'email' => $email,
                    'name' => $nome,
                    'administrador' => $administrador,
                    'papel' => $papel,
                    'token_hash' => hash('sha256', $token),
                    'convidado_por' => $adminAtual->id,
                    'expires_at' => now()->addDays($validadeDias),
                ]);

                $this->auditoria->record(
                    'convite.utilizador.criado',
                    [
                        'empresa_id' => $empresa->id,
                        'convite_id' => $convite->id,
                        'papel' => $papel,
                        'convidado_por_id' => $adminAtual->id,
                    ],
                    $convite,
                    $adminAtual,
                    'autorizacao',
                );

                return $convite;
            });
        });

        // Fora da transação: um rollback nunca deixa um e-mail enviado.
        Notification::route('mail', $convite->email)->notify(
            new ConviteDeUtilizador($token, (string) $convite->empresa->nome_comercial, $validadeDias)
        );

        Log::info('Convite de utilizador emitido.', [
            'empresa_id' => $convite->empresa_id,
            'convite_id' => $convite->id,
            'convidado_por' => $admin->id,
            'papel' => $papel,
        ]);

        return $convite;
    }

    /**
     * Procura o convite pelo token SEM contexto de empresa (quem aceita é
     * um visitante). Só devolve convites pendentes.
     */
    public function pendentePorToken(string $token): Convite
    {
        $convite = $this->tenants->semTenant(fn () => Convite::query()
            ->with('empresa')
            ->where('token_hash', hash('sha256', $token))
            ->pendentes()
            ->first());

        // Empresa eliminada logicamente: a relação vem a null (SoftDeletes). O convite
        // deixa de poder ser usado, com a mesma resposta de qualquer convite inválido.
        if ($convite === null || $convite->empresa === null) {
            throw new DomainException(self::MENSAGEM_INVALIDO);
        }

        return $convite;
    }

    /**
     * Cria o utilizador a partir do convite. O e-mail é o do convite (não
     * vem do formulário) e fica verificado: quem usou a ligação controla a caixa.
     */
    public function aceitar(string $token, string $nome, string $palavraPasse): User
    {
        $pendente = $this->pendentePorToken($token);

        try {
            return $this->tenants->comEmpresa((int) $pendente->empresa_id, function () use ($pendente, $nome, $palavraPasse) {
                return DB::transaction(function () use ($pendente, $nome, $palavraPasse) {
                    $empresa = Empresa::query()->lockForUpdate()->find($pendente->empresa_id);

                    // Eliminada entre o GET e o POST: o convite deixa de valer.
                    if ($empresa === null) {
                        throw new DomainException(self::MENSAGEM_INVALIDO);
                    }

                    // Relê com bloqueio: dois pedidos com o mesmo token não passam ambos.
                    $convite = Convite::query()->pendentes()->lockForUpdate()->find($pendente->id);

                    if ($convite === null || User::query()->where('email', $convite->email)->exists()) {
                        throw new DomainException(self::MENSAGEM_INVALIDO);
                    }

                    $limite = $this->limites->limite($empresa, 'max_utilizadores');

                    if ($limite !== null && $empresa->utilizadores()->where('ativo', true)->count() >= $limite) {
                        throw new DomainException(
                            'A empresa atingiu o limite de utilizadores do plano. Pede ao administrador para libertar uma vaga.'
                        );
                    }

                    $utilizador = User::create([
                        'empresa_id' => $empresa->id,
                        'name' => $nome,
                        'email' => $convite->email,
                        'password' => $palavraPasse,
                    ]);
                    $utilizador->markEmailAsVerified();

                    $papel = (bool) $convite->administrador
                        ? 'Administrador'
                        : ($convite->papel ?: 'Utilizador');

                    $this->atribuirPapel($utilizador, (int) $empresa->id, $papel);

                    $convite->forceFill(['aceite_em' => now()])->save();

                    $this->auditoria->record(
                        'convite.utilizador.aceite',
                        [
                            'empresa_id' => $empresa->id,
                            'convite_id' => $convite->id,
                            'utilizador_id' => $utilizador->id,
                            'papel' => $papel,
                        ],
                        $convite,
                        $utilizador,
                        'autorizacao',
                    );

                    Log::info('Convite aceite.', [
                        'empresa_id' => $empresa->id,
                        'convite_id' => $convite->id,
                        'utilizador_id' => $utilizador->id,
                    ]);

                    return $utilizador;
                });
            });
        } catch (UniqueConstraintViolationException) {
            // Corrida: o mesmo e-mail foi registado entre a verificação e o insert.
            throw new DomainException(self::MENSAGEM_INVALIDO);
        }
    }

    /** Idempotente: revogar um convite que já não está pendente não faz nada. */
    public function revogar(User $admin, Convite $convite): void
    {
        if (! $admin->ativo || $admin->empresa_id === null
            || (int) $convite->empresa_id !== (int) $admin->empresa_id) {
            throw new DomainException('O convite não pertence à tua empresa ou a conta não está ativa.');
        }

        $this->tenants->comEmpresa((int) $admin->empresa_id, function () use ($admin, $convite): void {
            DB::transaction(function () use ($admin, $convite): void {
                $empresa = Empresa::query()->lockForUpdate()->findOrFail($admin->empresa_id);
                $adminAtual = User::query()
                    ->where('empresa_id', $empresa->id)
                    ->lockForUpdate()
                    ->findOrFail($admin->id);

                if (! $adminAtual->ativo || ! $adminAtual->can(PapeisCore::UTILIZADORES_CONVIDAR)) {
                    throw new DomainException('A conta não tem autorização atual para revogar convites.');
                }

                $conviteAtual = Convite::query()
                    ->whereKey($convite->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $papel = (bool) $conviteAtual->administrador
                    ? 'Administrador'
                    : ($conviteAtual->papel ?: 'Utilizador');

                if (in_array($papel, ['Administrador', 'Gestor'], true) && ! $adminAtual->hasRole('Administrador')) {
                    throw new DomainException('Só um Administrador pode revogar convites de Gestor ou Administrador.');
                }

                $alterados = Convite::query()
                    ->whereKey($conviteAtual->id)
                    ->pendentes()
                    ->update(['revogado_em' => now()]);

                if ($alterados > 0) {
                    $this->auditoria->record(
                        'convite.utilizador.revogado',
                        [
                            'empresa_id' => $adminAtual->empresa_id,
                            'convite_id' => $conviteAtual->id,
                            'papel' => $papel,
                            'revogado_por_id' => $adminAtual->id,
                        ],
                        $conviteAtual,
                        $adminAtual,
                        'autorizacao',
                    );
                }
            });
        });
    }

    protected function lugaresOcupados(Empresa $empresa): int
    {
        return $empresa->utilizadores()->where('ativo', true)->count()
            + Convite::query()->pendentes()->count();
    }

    protected function atribuirPapel(User $utilizador, int $empresaId, string $nomePapel): void
    {
        if (! in_array($nomePapel, ['Administrador', 'Gestor', 'Operador', 'Utilizador'], true)) {
            throw new DomainException('O papel do convite não é válido.');
        }

        // Gestor/Operador têm permissões provisionadas por empresa; nunca criar
        // silenciosamente um destes papéis sem o respetivo conjunto de permissões.
        if (in_array($nomePapel, ['Gestor', 'Operador'], true)) {
            $papel = Role::query()
                ->where('name', $nomePapel)
                ->where('guard_name', 'web')
                ->where('empresa_id', $empresaId)
                ->first();

            if ($papel === null) {
                throw new DomainException('O papel operacional não está provisionado nesta empresa.');
            }
        } else {
            // 'empresa_id' explícito: sem ele o firstOrCreate reutilizaria o papel de outra empresa.
            $papel = Role::firstOrCreate([
                'name' => $nomePapel,
                'guard_name' => 'web',
                'empresa_id' => $empresaId,
            ]);
        }

        // O team do Spatie já está definido por comEmpresa() e é reposto no fim.
        $utilizador->assignRole($papel);
    }
}
