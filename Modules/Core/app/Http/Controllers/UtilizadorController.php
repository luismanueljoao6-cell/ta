<?php

namespace Modules\Core\Http\Controllers;

use DomainException;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Modules\Core\Contracts\AuditLoggerInterface;
use Modules\Core\Contracts\CatalogoCapacidadesInterface;
use Modules\Core\Contracts\LimitesDaEmpresa;
use Modules\Core\Http\Requests\ConfirmarPalavraPasseRequest;
use Modules\Core\Http\Requests\ConvidarUtilizadorRequest;
use Modules\Core\Models\ConcessaoPermissao;
use Modules\Core\Models\Convite;
use Modules\Core\Models\Empresa;
use Modules\Core\Models\User;
use Modules\Core\Services\ConviteService;
use Modules\Core\Services\DoisFatoresService;
use Modules\Core\Services\ServicoConcessaoPermissoes;
use Modules\Core\Services\ServicoGestaoPapeis;
use Modules\Core\Services\SessaoDispositivoService;
use Modules\Core\Support\Acesso;
use Modules\Core\Support\PapeisCore;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Utilizadores da empresa. Novos utilizadores entram por convite
 * (ConviteService): recebem uma ligação por e-mail e escolhem eles
 * próprios a palavra-passe. O administrador nunca a conhece.
 */
class UtilizadorController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        protected LimitesDaEmpresa $limites,
        protected ConviteService $convites,
        protected AuditLoggerInterface $auditoria,
    ) {
        // A promoção de propriedades já trata da inicialização das dependências.
    }

    public function index(Request $request): View
    {
        $this->authorize('viewAny', User::class);
        $this->authorize('viewAny', Convite::class);
        $this->garantirPermissao($request->user(), PapeisCore::UTILIZADORES_VER);

        $utilizadores = $request->user()->empresa->utilizadores()->orderBy('name')->get();
        $capacidadesCatalogadas = app(CatalogoCapacidadesInterface::class)->todas();

        // Consulta o resolver central para apresentar apenas capacidades realmente efetivas.
        // Não calcula permissões por papel nesta camada nem confia em pivots diretos do Spatie.
        $capacidadesPorUtilizador = $utilizadores->mapWithKeys(function (User $utilizador) use ($capacidadesCatalogadas): array {
            $efetivas = collect($capacidadesCatalogadas)
                ->filter(fn (array $capacidade): bool => $utilizador->can($capacidade['id']))
                ->groupBy('modulo');

            return [
                $utilizador->id => [
                    'papeis' => $utilizador->getRoleNames()->values(),
                    'capacidades' => $efetivas,
                ],
            ];
        });

        return view('core::utilizadores.index', [
            'utilizadores' => $utilizadores,
            'capacidadesPorUtilizador' => $capacidadesPorUtilizador,
            // A TenantScope do model restringe aos convites desta empresa.
            'convites' => Convite::query()->pendentes()->latest()->get(),
            'concessoes' => ConcessaoPermissao::query()
                ->with('permissao')
                ->where('ativa', true)
                ->get()
                ->groupBy('utilizador_id'),
            'permissoesDelegaveis' => PapeisCore::PERMISSOES_DELEGAVEIS,
            'permissoesPorPapel' => PapeisCore::PERMISSOES_POR_PAPEL,
        ]);
    }

    public function store(ConvidarUtilizadorRequest $request): RedirectResponse
    {
        $this->authorize('create', Convite::class);
        $admin = $request->user();
        $email = $request->validated('email');

        try {
            $this->convites->convidar(
                $admin,
                $email,
                $request->validated('name'),
                $request->boolean('administrador') || $request->validated('papel') === 'Administrador',
                $request->validated('papel'),
            );
        } catch (DomainException $e) {
            return back()->withInput()->with('erro', $e->getMessage());
        } catch (Throwable $e) {
            Log::error('Falha ao enviar convite', ['empresa_id' => $admin->empresa_id, 'erro_tipo' => $e::class]);

            return back()->withInput()->with(
                'erro',
                'Não foi possível enviar o convite. Tenta novamente (convidar o mesmo e-mail outra vez substitui o convite anterior).'
            );
        }

        return back()->with('sucesso', "Convite enviado para {$email}.");
    }

    public function alterarPapel(Request $request, int $utilizador, ServicoGestaoPapeis $servico): RedirectResponse
    {
        $alvo = User::query()
            ->where('empresa_id', (int) $request->user()->empresa_id)
            ->findOrFail($utilizador);

        $this->authorize('changeRole', $alvo);

        $dados = $request->validate([
            'papel' => ['required', 'string', Rule::in(['Administrador', 'Gestor', 'Operador', 'Utilizador'])],
        ]);

        try {
            $servico->alterar($request->user(), $alvo, $dados['papel']);
        } catch (DomainException $e) {
            return back()->with('erro', $e->getMessage());
        }

        return back()->with('sucesso', 'Papel do utilizador atualizado.');
    }

    public function revogarConvite(Request $request, Convite $convite): RedirectResponse
    {
        $admin = $request->user();

        $this->authorize('revoke', $convite);
        $this->garantirPermissao($admin, PapeisCore::UTILIZADORES_CONVIDAR);

        // O binding já é filtrado pela TenantScope (convite de outra empresa
        // = 404); esta verificação é a segunda barreira e não deve sair.
        abort_unless((int) $admin->empresa_id === (int) $convite->empresa_id, 403);

        $this->convites->revogar($admin, $convite);

        return back()->with('sucesso', 'Convite revogado.');
    }

    public function concederPermissao(Request $request, User $utilizador, ServicoConcessaoPermissoes $servico): RedirectResponse
    {
        $dados = $request->validate([
            'permissao' => ['required', 'string', Rule::in(PapeisCore::PERMISSOES_DELEGAVEIS)],
            'motivo' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $servico->conceder($request->user(), $utilizador, $dados['permissao'], $dados['motivo'] ?? null);
        } catch (DomainException $e) {
            return back()->with('erro', $e->getMessage());
        }

        return back()->with('sucesso', 'Permissão concedida ao utilizador.');
    }

    public function revogarPermissao(Request $request, int $concessao, ServicoConcessaoPermissoes $servico): RedirectResponse
    {
        // A concessão usa TenantScope; resolver o ID só depois do middleware tenant
        // evita que o binding implícito corra antes de existir contexto de empresa.
        $registo = ConcessaoPermissao::query()->findOrFail($concessao);

        try {
            $servico->revogar($request->user(), $registo);
        } catch (DomainException $e) {
            return back()->with('erro', $e->getMessage());
        }

        return back()->with('sucesso', 'Permissão revogada.');
    }

    public function alternarAtivo(Request $request, User $utilizador): RedirectResponse
    {
        $admin = $request->user();

        $this->authorize('setActive', $utilizador);
        $this->garantirPermissao($admin, PapeisCore::UTILIZADORES_GERIR);

        // User não usa BelongsToTenant (ver nota no model), por isso o
        // route model binding NÃO filtra por empresa — esta verificação
        // explícita é a única barreira contra desativar alguém de outra
        // empresa, e nunca deve ser removida.
        abort_unless($admin->empresa_id === $utilizador->empresa_id, 403);

        $dados = $request->validate([
            'ativo' => ['required', 'boolean'],
        ]);
        $ativoPretendido = (bool) $dados['ativo'];

        if ((int) $admin->id === (int) $utilizador->id && $ativoPretendido === false) {
            return back()->with('erro', 'Não podes desativar a tua própria conta.');
        }

        try {
            [$utilizadorAtual, $mensagem] = DB::transaction(function () use ($admin, $utilizador, $ativoPretendido) {
                $empresa = Empresa::query()
                    ->lockForUpdate()
                    ->findOrFail($admin->empresa_id);

                // Relê quem atua sob o bloqueio da empresa. Dois utilizadores com permissão para gerir contas podem atuar em simultâneo;
                // sem esta releitura o segundo, já desativado pelo primeiro, ainda poderia
                // desativar o outro. Quem atua nunca é o alvo
                // (desativar a própria conta é recusado acima), por isso fica sempre um.
                $atorAtual = User::query()
                    ->where('empresa_id', $empresa->id)
                    ->lockForUpdate()
                    ->find($admin->id);

                abort_unless(
                    $atorAtual !== null
                        && $atorAtual->ativo
                        && Acesso::pode($atorAtual, PapeisCore::UTILIZADORES_GERIR),
                    403,
                );

                $utilizadorAtual = User::query()
                    ->where('empresa_id', $empresa->id)
                    ->lockForUpdate()
                    ->findOrFail($utilizador->id);

                // O pedido declara o estado final: repetições e retries são
                // idempotentes e nunca invertem acidentalmente o estado.
                if ((bool) $utilizadorAtual->ativo === $ativoPretendido) {
                    return [$utilizadorAtual, null];
                }

                // Reativar também conta para o limite. A contagem e a
                // alteração ficam serializadas pela linha da empresa.
                if ($ativoPretendido && ($mensagem = $this->mensagemSeLimiteAtingido($empresa))) {
                    return [null, $mensagem];
                }

                $utilizadorAtual->update(['ativo' => $ativoPretendido]);

                // Conta desativada perde também as credenciais de API (Sanctum).
                if ($ativoPretendido === false) {
                    $utilizadorAtual->tokens()->delete();
                }

                $this->auditoria->record(
                    'utilizador.estado.alterado',
                    [
                        'empresa_id' => $empresa->id,
                        'utilizador_id' => $utilizadorAtual->id,
                        'ativo' => $ativoPretendido,
                        'alterado_por_id' => $atorAtual->id,
                    ],
                    $utilizadorAtual,
                    $atorAtual,
                    'autorizacao',
                );

                return [$utilizadorAtual, null];
            });
        } catch (HttpExceptionInterface $e) {
            // Autorização negada dentro da transação (403): não é uma falha técnica.
            throw $e;
        } catch (Throwable $e) {
            Log::error('Falha ao alterar estado do utilizador', [
                'empresa_id' => $admin->empresa_id,
                'utilizador_id' => $utilizador->id,
                'erro_tipo' => $e::class,
            ]);

            return back()->with('erro', 'Não foi possível alterar o estado do utilizador. Tenta novamente.');
        }

        if ($mensagem !== null) {
            return back()->with('erro', $mensagem);
        }

        return back()->with('sucesso', $utilizadorAtual->ativo ? 'Utilizador está ativo.' : 'Utilizador está desativado.');
    }

    /**
     * Repõe o 2FA de outro utilizador da mesma empresa.
     * Exige reautenticação do administrador e revalida autorização sob bloqueio.
     */
    public function reporDoisFatores(ConfirmarPalavraPasseRequest $request, User $utilizador): RedirectResponse
    {
        $admin = $request->user();

        $this->authorize('resetTwoFactors', $utilizador);
        abort_unless($admin->isNot($utilizador), 403);
        abort_unless((int) $admin->empresa_id === (int) $utilizador->empresa_id, 403);

        try {
            $sessoesRevogadas = DB::transaction(function () use ($admin, $utilizador) {    
                $empresa = Empresa::query()->lockForUpdate()->findOrFail($admin->empresa_id);
    
                $atorAtual = User::query()
                    ->where('empresa_id', $empresa->id)
                    ->lockForUpdate()
                    ->findOrFail($admin->id);
    
                abort_unless(
                    $atorAtual->ativo
                        && Acesso::pode($atorAtual, PapeisCore::UTILIZADORES_2FA_REPOR),
                    403,
                );
    
                $alvo = User::query()
                    ->where('empresa_id', $empresa->id)
                    ->lockForUpdate()
                    ->findOrFail($utilizador->id);
    
                app(DoisFatoresService::class)->reporPorAdministrador($alvo);
                $sessoesRevogadas = app(SessaoDispositivoService::class)->revogarTodas($alvo);
    
                $this->auditoria->record(
                    'utilizador.2fa.reposto',
                    [
                        'empresa_id' => $empresa->id,
                        'utilizador_id' => $alvo->id,
                        'reposto_por_id' => $atorAtual->id,
                        'sessoes_revogadas' => $sessoesRevogadas,
                    ],
                    $alvo,
                    $atorAtual,
                    'autorizacao',
                );
    
                return $sessoesRevogadas;
            
            });
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::error('Falha ao repor 2FA e revogar sessões do utilizador.', [
                'ator_id' => $admin->id,
                'utilizador_id' => $utilizador->id,
                'empresa_id' => $admin->empresa_id,
                'erro_tipo' => $e::class,
            ]);

            return back()->with('erro', 'Não foi possível concluir a reposição do 2FA e a revogação das sessões. Nenhuma alteração transacional foi confirmada; tenta novamente.');
        }

        Log::info('Administrador repôs a autenticação em dois fatores de um utilizador.', [
            'ator_id' => $admin->id,
            'utilizador_id' => $utilizador->id,
            'empresa_id' => $admin->empresa_id,
        ]);

        $mensagem = 'A configuração 2FA foi reposta e os tokens de API foram revogados. O utilizador terá de configurar novamente a verificação em dois passos.';

        if ($sessoesRevogadas === null) {
            $mensagem .= ' Não foi possível gerir as sessões web: confirma se SESSION_DRIVER=database e se a tabela de sessões existe.';
        } elseif ($sessoesRevogadas > 0) {
            $mensagem .= " Foram terminadas {$sessoesRevogadas} sessão(ões) web.";
        } else {
            $mensagem .= ' Não existiam sessões web ativas para terminar.';
        }

        return back()->with('sucesso', $mensagem);
    }

    protected function mensagemSeLimiteAtingido(Empresa $empresa): ?string
    {
        $limite = $this->limites->limite($empresa, 'max_utilizadores');

        if ($limite === null) {
            return null;
        }

        if ($empresa->utilizadores()->where('ativo', true)->count() < $limite) {
            return null;
        }

        return "O plano atual permite no máximo {$limite} utilizador(es) ativo(s). Desativa alguém ou passa para um plano superior.";
    }

    protected function garantirPermissao(User $utilizador, string $permissao): void
    {
        abort_unless(Acesso::pode($utilizador, $permissao), 403);
    }
}
