<?php

namespace Modules\Subscricoes\Services;

use DomainException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Core\Models\Empresa;
use Modules\Core\Models\User;
use Modules\Core\Services\TenantManager;
use Modules\Core\Services\TenantService;
use Modules\Subscricoes\Exceptions\GatewayPagamentoException;
use Modules\Subscricoes\Exceptions\PedidoEmPreparacaoException;
use Modules\Subscricoes\Models\Pagamento;
use Modules\Subscricoes\Models\Plano;
use Modules\Subscricoes\Models\Subscricao;
use Modules\Subscricoes\Notifications\RenovacaoProximaNotification;
use Modules\Subscricoes\Services\Gateways\Contracts\GatewayPagamentoInterface;
use Modules\Subscricoes\Services\Gateways\ProxyPayGateway;
use Throwable;

class SubscricaoService
{
    public function __construct(
        protected GatewayPagamentoInterface $gateway,
        protected TenantService $tenantService,
        protected TenantManager $tenantManager,
    ) {}

    /**
     * Cria uma subscrição e uma intenção de pagamento de forma serializada
     * por empresa. A chamada HTTP ao gateway fica fora da transação.
     *
     * Se já existir uma referência válida para o mesmo plano, reutiliza-a.
     * Se outro pedido estiver a criar a referência, não cria uma segunda
     * cobrança: pede ao cliente para repetir o pedido após a primeira operação.
     *
     * @throws Throwable
     */
    public function iniciar(Empresa $empresa, Plano $plano): Pagamento
    {
        try {
            $this->garantirGatewayConfigurado();

            if (! $plano->ativo) {
                throw new DomainException('Este plano não está disponível para novas subscrições.');
            }

            [$subscricao, $pagamento, $reutilizado] = $this->tenantManager->semTenant(
                fn () => DB::transaction(function () use ($empresa, $plano) {
                    // Serializa pedidos simultâneos de subscrição da mesma empresa.
                    $empresaBloqueada = Empresa::query()->lockForUpdate()->findOrFail($empresa->id);

                    $existente = Pagamento::query()
                        ->where('empresa_id', $empresaBloqueada->id)
                        ->where('estado', 'pendente')
                        ->where('expira_em', '>', now())
                        ->whereHas('subscricao', fn ($query) => $query->where('estado', 'pendente'))
                        ->with('subscricao')
                        ->latest('id')
                        ->first();

                    // Pedido que nunca chegou a ter referência e já passou do tempo razoável
                    // de uma chamada ao gateway: foi abandonado (processo morto a meio).
                    // Descarta-o em vez de bloquear a empresa até ele expirar (dias).
                    if ($existente && $this->descartarPreparacaoAbandonada($existente)) {
                        $existente->subscricao->update(['estado' => 'cancelada', 'cancelada_em' => now()]);
                        $existente = null;
                    }

                    if ($existente) {
                        if ((int) $existente->subscricao->plano_id !== (int) $plano->id) {
                            throw new DomainException(
                                'Já existe um pagamento pendente para outro plano. Conclua ou deixe expirar esse pagamento antes de mudar de plano.'
                            );
                        }

                        return [null, $existente, true];
                    }

                    $subscricao = Subscricao::create([
                        'empresa_id' => $empresaBloqueada->id,
                        'plano_id' => $plano->id,
                        'periodo_dias' => $plano->periodo_dias,
                        'preco' => $plano->preco,
                        'moeda' => $plano->moeda,
                        'limites' => $plano->limites ?? [],
                        'servicos' => $plano->servicos ?? [],
                        'estado' => 'pendente',
                        'renovacao_automatica' => true,
                    ]);

                    $pagamento = $this->criarPagamento($subscricao, $plano);

                    return [$subscricao, $pagamento, false];
                })
            );

            if ($reutilizado) {
                if (! $pagamento->referencia_externa) {
                    throw new PedidoEmPreparacaoException(
                        'Já existe um pedido de pagamento em preparação para este plano. Tente novamente dentro de instantes.'
                    );
                }

                $this->garantirEstadoPendenteSeNecessario($empresa);

                Log::info('Referência de pagamento pendente reutilizada', [
                    'empresa_id' => $empresa->id,
                    'pagamento_id' => $pagamento->id,
                ]);

                return $this->tenantManager->semTenant(
                    fn () => $pagamento->fresh(['subscricao.plano'])
                );
            }

            try {
                $pagamento = $this->pedirReferenciaAoGateway($pagamento);
            } catch (Throwable $e) {
                $this->tenantManager->semTenant(function () use ($subscricao) {
                    $subscricao->update(['estado' => 'cancelada', 'cancelada_em' => now()]);
                });

                throw $e;
            }

            // A chamada externa não é transacional. A reconciliação pode ter
            // expirado esta preparação enquanto o gateway respondia. Revalidar
            // pagamento e subscrição sob lock antes de devolver a referência.
            $podeEntregar = $this->tenantManager->semTenant(fn () => DB::transaction(function () use ($pagamento) {
                $pagamentoAtual = Pagamento::query()->lockForUpdate()->findOrFail($pagamento->id);
                $subscricaoAtual = Subscricao::query()->lockForUpdate()->findOrFail($pagamentoAtual->subscricao_id);

                // O webhook pode confirmar a cobrança logo após a referência
                // ser persistida e antes desta validação final. Nesse caso a
                // operação já foi concluída legitimamente: não cancelar a referência.
                if (
                    $pagamentoAtual->estado === 'confirmado'
                    && $subscricaoAtual->estado === 'ativa'
                ) {
                    return true;
                }

                if (
                    $pagamentoAtual->estado !== 'pendente'
                    || $subscricaoAtual->estado !== 'pendente'
                    || $pagamentoAtual->expira_em === null
                    || $pagamentoAtual->expira_em->isPast()
                ) {
                    if ($pagamentoAtual->estado === 'pendente') {
                        $pagamentoAtual->update(['estado' => 'expirado']);
                    }

                    return false;
                }

                return true;
            }));

            if (! $podeEntregar) {
                try {
                    if (method_exists($this->gateway, 'cancelarReferencia')) {
                        $this->gateway->cancelarReferencia($pagamento);
                    } else {
                        throw new DomainException('O gateway não suporta cancelamento de referências.');
                    }
                } catch (Throwable $e) {
                    $this->registarFalhaCancelamentoRemoto($pagamento, $e);
                    Log::critical('Referência inicial invalidada localmente, mas o cancelamento remoto falhou ou não é suportado', [
                        'subscricao_id' => $pagamento->subscricao_id,
                        'pagamento_id' => $pagamento->id,
                        'gateway' => $this->gateway->identificador(),
                        'erro_tipo' => get_class($e),
                    ]);
                }

                Log::warning('Referência inicial invalidada durante a chamada ao gateway; notificação omitida', [
                    'empresa_id' => $empresa->id,
                    'pagamento_id' => $pagamento->id,
                ]);

                return $this->tenantManager->semTenant(
                    fn () => $pagamento->fresh(['subscricao.plano'])
                );
            }

            // Só bloquear a empresa depois de o gateway ter criado e validado
            // a referência; uma preparação invalidada não bloqueia o acesso.
            $this->garantirEstadoPendenteSeNecessario($empresa);

            Log::info('Subscrição iniciada, aguarda pagamento', [
                'empresa_id' => $empresa->id,
                'plano_id' => $plano->id,
                'pagamento_id' => $pagamento->id,
                'referencia_externa_presente' => (bool) $pagamento->referencia_externa,
            ]);

            return $this->tenantManager->semTenant(
                fn () => $pagamento->fresh(['subscricao.plano'])
            );
        } catch (Throwable $e) {
            Log::error('Falha ao iniciar subscrição', [
                'empresa_id' => $empresa->id,
                'plano_id' => $plano->id,
                'erro_tipo' => get_class($e),
            ]);

            throw $e;
        }
    }

    /**
     * Gera uma referência para o próximo período. A operação é idempotente:
     * se já houver uma referência pendente para esta subscrição, reutiliza-a.
     */
    public function gerarRenovacao(Subscricao $subscricao): Pagamento
    {
        return $this->tenantManager->semTenant(function () use ($subscricao) {
            [$subscricaoBloqueada, $pagamento, $reutilizado] = DB::transaction(function () use ($subscricao) {
                $subscricaoBloqueada = Subscricao::query()
                    ->lockForUpdate()
                    ->with('plano', 'empresa')
                    ->findOrFail($subscricao->id);

                // A rotina diária pode ter lido esta subscrição antes de um
                // administrador cancelar a renovação. Revalidar sob lock evita
                // criar uma cobrança depois de o cancelamento já ter sido gravado.
                if (
                    $subscricaoBloqueada->estado !== 'ativa'
                    || ! $subscricaoBloqueada->renovacao_automatica
                    || $subscricaoBloqueada->termina_em === null
                    || $subscricaoBloqueada->termina_em->isPast()
                ) {
                    throw new DomainException(
                        'Só é possível gerar uma renovação automática para uma subscrição ativa, ainda válida e com renovação automática ligada.'
                    );
                }

                $existente = Pagamento::query()
                    ->where('subscricao_id', $subscricaoBloqueada->id)
                    ->where('estado', 'pendente')
                    ->where('expira_em', '>', now())
                    ->latest('id')
                    ->first();

                // Referência de renovação abandonada a meio (sem referência externa).
                if ($existente && $this->descartarPreparacaoAbandonada($existente)) {
                    $existente = null;
                }

                if ($existente) {
                    return [$subscricaoBloqueada, $existente, true];
                }

                return [
                    $subscricaoBloqueada,
                    $this->criarPagamento($subscricaoBloqueada, $subscricaoBloqueada->plano),
                    false,
                ];
            });

            if ($reutilizado && ! $pagamento->referencia_externa) {
                throw new PedidoEmPreparacaoException(
                    'Já existe uma referência de renovação em preparação. Tente novamente dentro de instantes.'
                );
            }

            if (! $reutilizado) {
                $pagamento = $this->pedirReferenciaAoGateway($pagamento);

                // A chamada externa não é transacional: cancelar a renovação
                // enquanto o gateway responde pode invalidar esta referência.
                // Revalidar sempre sob lock antes de a comunicar ao cliente.
                $podeNotificar = $this->tenantManager->semTenant(fn () => DB::transaction(function () use ($pagamento) {
                    $pagamentoAtual = Pagamento::query()->lockForUpdate()->findOrFail($pagamento->id);
                    $subscricaoAtual = Subscricao::query()->lockForUpdate()->findOrFail($pagamentoAtual->subscricao_id);

                    if (
                        $pagamentoAtual->estado !== 'pendente'
                        || $subscricaoAtual->estado !== 'ativa'
                        || ! $subscricaoAtual->renovacao_automatica
                        || $subscricaoAtual->termina_em === null
                        || $subscricaoAtual->termina_em->isPast()
                    ) {
                        if ($pagamentoAtual->estado === 'pendente') {
                            $pagamentoAtual->update(['estado' => 'expirado']);
                        }

                        return false;
                    }

                    return true;
                }));

                if (! $podeNotificar) {
                    try {
                        if (method_exists($this->gateway, 'cancelarReferencia')) {
                            $this->gateway->cancelarReferencia($pagamento);
                        }
                    } catch (Throwable $e) {
                        $this->registarFalhaCancelamentoRemoto($pagamento, $e);
                        Log::critical('Referência localmente invalidada, mas o cancelamento remoto falhou', [
                            'subscricao_id' => $pagamento->subscricao_id,
                            'pagamento_id' => $pagamento->id,
                            'referencia_externa_presente' => (bool) $pagamento->referencia_externa,
                            'erro_tipo' => get_class($e),
                        ]);
                    }

                    Log::warning('Referência de renovação invalidada durante a chamada ao gateway; notificação omitida', [
                        'subscricao_id' => $pagamento->subscricao_id,
                        'pagamento_id' => $pagamento->id,
                    ]);

                    return $pagamento->fresh(['subscricao.plano']);
                }
            }

            if (! $reutilizado) {
                $subscricaoBloqueada->loadMissing('plano', 'empresa');

                $subscricaoBloqueada->empresa->utilizadores()->where('ativo', true)->get()
                    ->each(function (User $utilizador) use ($subscricaoBloqueada, $pagamento) {
                        try {
                            $utilizador->notify(new RenovacaoProximaNotification(
                                $subscricaoBloqueada->termina_em->format('d/m/Y'),
                                (string) $pagamento->referencia_externa,
                                (string) $pagamento->valor,
                                $pagamento->moeda,
                                $pagamento->expira_em->format('d/m/Y'),
                            ));
                        } catch (Throwable $e) {
                            Log::warning('Referência de renovação gerada, mas o aviso falhou', [
                                'utilizador_id' => $utilizador->id,
                                'erro_tipo' => get_class($e),
                            ]);
                        }
                    });
            }

            Log::info($reutilizado ? 'Referência de renovação reutilizada' : 'Referência de renovação gerada', [
                'subscricao_id' => $subscricaoBloqueada->id,
                'pagamento_id' => $pagamento->id,
            ]);

            return $pagamento->fresh(['subscricao.plano']);
        });
    }

    /**
     * Cancela a renovação automática; o acesso mantém-se até termina_em.
     */
    public function cancelarRenovacao(Subscricao $subscricao): Subscricao
    {
        $atualizada = DB::transaction(function () use ($subscricao) {
            $bloqueada = Subscricao::query()
                ->lockForUpdate()
                ->findOrFail($subscricao->id);

            if ($bloqueada->estado !== 'ativa') {
                throw new DomainException(
                    'Só é possível cancelar a renovação de uma subscrição ativa.'
                );
            }

            $bloqueada->update([
                'renovacao_automatica' => false,
                'cancelada_em' => now(),
            ]);

            return $bloqueada->fresh();
        });

        // Invalidar referências de renovação ainda não pagas. Fazemos isto
        // depois de gravar o cancelamento para não inverter a ordem de locks.
        $pendentes = $this->tenantManager->semTenant(fn () => Pagamento::query()
            ->where('subscricao_id', $atualizada->id)
            ->where('estado', 'pendente')
            ->get());

        $this->tenantManager->semTenant(fn () => Pagamento::query()
            ->where('subscricao_id', $atualizada->id)
            ->where('estado', 'pendente')
            ->update(['estado' => 'expirado']));

        foreach ($pendentes as $pendente) {
            if (! $pendente->referencia_externa) {
                continue;
            }

            try {
                if (method_exists($this->gateway, 'cancelarReferencia')) {
                    $this->gateway->cancelarReferencia($pendente);
                }
            } catch (Throwable $e) {
                $this->registarFalhaCancelamentoRemoto($pendente, $e);
                Log::critical('Pagamento expirado localmente, mas a referência externa não foi cancelada', [
                    'subscricao_id' => $atualizada->id,
                    'pagamento_id' => $pendente->id,
                    'referencia_externa_presente' => (bool) $pendente->referencia_externa,
                    'erro_tipo' => get_class($e),
                ]);
            }
        }

        Log::info('Renovação automática cancelada', ['subscricao_id' => $atualizada->id]);

        return $atualizada;
    }

    public function retomarRenovacao(Subscricao $subscricao): Subscricao
    {
        $atualizada = DB::transaction(function () use ($subscricao) {
            $bloqueada = Subscricao::query()
                ->lockForUpdate()
                ->findOrFail($subscricao->id);

            if (
                $bloqueada->estado !== 'ativa'
                || $bloqueada->termina_em === null
                || $bloqueada->termina_em->isPast()
            ) {
                throw new DomainException(
                    'Só é possível retomar a renovação automática de uma subscrição ativa e ainda válida.'
                );
            }

            $bloqueada->update([
                'renovacao_automatica' => true,
                'cancelada_em' => null,
            ]);

            return $bloqueada->fresh();
        });

        Log::info('Renovação automática retomada', ['subscricao_id' => $atualizada->id]);

        return $atualizada;
    }

    /**
     * Um pagamento 'pendente' sem referência externa só é legítimo enquanto o
     * pedido que o criou está a falar com o gateway (segundos). Passado esse
     * prazo o processo morreu a meio: a referência nunca foi mostrada a ninguém
     * e deixá-lo vivo bloquearia novas tentativas até expirar (dias).
     * Chamado sob lock da empresa/subscrição.
     */
    protected function descartarPreparacaoAbandonada(Pagamento $pagamento): bool
    {
        if ($pagamento->referencia_externa || $pagamento->created_at === null) {
            return false;
        }

        $minutos = max(1, (int) Config::get('subscricoes.preparacao_abandonada_minutos', 2));

        if ($pagamento->created_at->gt(now()->subMinutes($minutos))) {
            return false;
        }

        $pagamento->update(['estado' => 'expirado']);

        Log::warning('Pedido de pagamento sem referência abandonado — descartado', [
            'pagamento_id' => $pagamento->id,
            'subscricao_id' => $pagamento->subscricao_id,
        ]);

        return true;
    }

    protected function precoAplicavel(Subscricao $subscricao, Plano $plano): mixed
    {
        if (Config::get('subscricoes.renovacao_preco', 'contratado') === 'atual') {
            return $plano->preco;
        }

        return $subscricao->preco ?? $plano->preco;
    }

    /**
     * Marca a referência para o cancelamento remoto ser repetido pela
     * reconciliação (php artisan subscricoes:reconciliar).
     */
    protected function registarFalhaCancelamentoRemoto(Pagamento $pagamento, Throwable $e): void
    {
        try {
            $this->tenantManager->semTenant(fn () => Pagamento::query()
                ->whereKey($pagamento->id)
                ->update([
                    'cancelamento_remoto_pendente' => true,
                    'cancelamento_remoto_erro' => 'Falha ao cancelar a referência no fornecedor.',
                ]));
        } catch (Throwable $inner) {
            Log::error('Não foi possível marcar o cancelamento remoto como pendente', [
                'pagamento_id' => $pagamento->id,
                'erro_tipo' => get_class($inner),
            ]);
        }
    }

    /**
     * Em produção, nunca emite cobranças com a ProxyPay mal configurada
     * (sem chave, sem entidade Multicaixa ou apontada à sandbox): o cliente
     * não conseguiria pagar. Ver ConfiguracaoPagamentoValidator.
     *
     * @throws GatewayPagamentoException
     */
    protected function garantirGatewayConfigurado(): void
    {
        if (! app()->isProduction() || ! $this->gateway instanceof ProxyPayGateway) {
            return;
        }

        $resultado = (new ConfiguracaoPagamentoValidator)->validar(
            (array) Config::get('subscricoes.gateways.proxypay', []),
            true,
        );

        if ($resultado['erros'] === []) {
            return;
        }

        Log::critical('Cobrança bloqueada: configuração de pagamento inválida', [
            'erros' => $resultado['erros'],
        ]);

        throw GatewayPagamentoException::falhaAoGerarReferencia(
            $this->gateway->identificador(),
            'configuração de pagamento inválida: '.implode(' ', $resultado['erros'])
        );
    }

    protected function garantirEstadoPendenteSeNecessario(Empresa $empresa): void
    {
        $this->tenantManager->semTenant(function () use ($empresa) {
            $this->tenantService->marcarPendenteSeSemAcesso($empresa);
        });
    }

    protected function criarPagamento(Subscricao $subscricao, Plano $plano): Pagamento
    {
        return Pagamento::create([
            'empresa_id' => $subscricao->empresa_id,
            'subscricao_id' => $subscricao->id,
            'gateway' => $this->gateway->identificador(),
            // Política de renovação (config subscricoes.renovacao_preco):
            // 'contratado' (omissão) mantém o preço da compra; 'atual' usa o do plano.
            'valor' => $this->precoAplicavel($subscricao, $plano),
            'moeda' => $subscricao->moeda ?? $plano->moeda,
            'estado' => 'pendente',
            'expira_em' => now()->addDays((int) Config::get('subscricoes.validade_referencia_dias', 3)),
        ]);
    }

    protected function pedirReferenciaAoGateway(Pagamento $pagamento): Pagamento
    {
        $resultado = null;

        try {
            $resultado = $this->gateway->gerarReferencia($pagamento);

            if (empty($resultado['referencia_externa'])) {
                throw GatewayPagamentoException::falhaAoGerarReferencia(
                    $this->gateway->identificador(),
                    'o gateway não devolveu uma referência externa'
                );
            }

            $pagamento->update([
                'referencia_externa' => (string) $resultado['referencia_externa'],
                'payload_bruto' => $resultado['payload'] ?? [],
            ]);

            return $pagamento->fresh();
        } catch (Throwable $e) {
            if (is_array($resultado) && ! empty($resultado['referencia_externa'])) {
                // O gateway criou a referência mas a gravação local falhou:
                // referência órfã — só a reconciliação manual a recupera.
                Log::critical('Referência criada no gateway mas não gravada localmente', [
                    'pagamento_id' => $pagamento->id,
                    'referencia_externa_presente' => true,
                    'erro_tipo' => get_class($e),
                ]);
            }

            $pagamento->update(['estado' => 'expirado']);

            throw $e;
        }
    }
}
