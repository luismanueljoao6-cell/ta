<?php

namespace Modules\Subscricoes\Services;

use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Core\Models\Empresa;
use Modules\Core\Models\User;
use Modules\Core\Services\TenantManager;
use Modules\Core\Services\TenantService;
use Modules\Core\Support\Servico;
use Modules\Subscricoes\Exceptions\GatewayPagamentoException;
use Modules\Subscricoes\Models\Pagamento;
use Modules\Subscricoes\Models\Subscricao;
use Modules\Subscricoes\Notifications\PagamentoConfirmadoNotification;
use Throwable;

class PagamentoService
{
    public function __construct(
        protected TenantService $tenantService,
        protected TenantManager $tenantManager,
    ) {}

    /**
     * Ponto único de confirmação de pagamento — chamado tanto pelo Job que
     * processa o webhook como pela confirmação manual (transferência
     * bancária reconciliada por um super admin).
     *
     * Um pagamento feito ANTES do fim da subscrição atual estende-a: os dias
     * que ainda restavam somam-se, nunca se perdem.
     *
     * @param  string|null  $valorRecebido  Valor pago segundo o gateway. Se
     *                                      informado e diferente do devido (a menos ou a mais), lança DomainException
     *                                      e NADA é confirmado. Nulo = sem verificação (confirmação manual).
     *
     * @throws DomainException|Throwable
     */
    public function confirmar(Pagamento $pagamento, array $payloadBruto = [], ?User $confirmadoPor = null, ?string $valorRecebido = null): Pagamento
    {
        try {
            // Bypass explícito e intencional: esta operação é despoletada
            // pelo gateway (webhook) ou por um super admin — nenhum tem um
            // "tenant atual". Ver TenantManager::semTenant().
            return $this->tenantManager->semTenant(function () use ($pagamento, $payloadBruto, $confirmadoPor, $valorRecebido) {
                [$resultado, $destinatarios, $aviso] = DB::transaction(function () use ($pagamento, $payloadBruto, $confirmadoPor, $valorRecebido) {
                    // Relê com lock: dois webhooks duplicados em paralelo
                    // não podem confirmar (e somar dias) duas vezes.
                    $pagamento = Pagamento::query()->lockForUpdate()->findOrFail($pagamento->id);

                    if ($pagamento->estado === 'confirmado') {
                        // Mesmo uma repetição idempotente deve validar o valor
                        // recebido: uma notificação divergente é uma anomalia
                        // financeira, não uma repetição legítima.
                        $this->validarValorRecebido($pagamento, $valorRecebido);

                        Log::info('Pagamento já estava confirmado — repetição idempotente validada', [
                            'pagamento_id' => $pagamento->id,
                        ]);

                        return [$pagamento, collect(), null];
                    }

                    // Um webhook atrasado não pode reativar uma subscrição
                    // a partir de uma referência expirada/cancelada. Se houve
                    // transferência real, a reconciliação deve ser explícita
                    // por um administrador, após confirmar o recebimento.
                    $reconciliacaoManual = $confirmadoPor !== null
                        && in_array($pagamento->estado, ['expirado', 'falhado'], true);

                    if (
                        $pagamento->estado !== 'pendente'
                        && ! $reconciliacaoManual
                    ) {
                        throw new DomainException(
                            "O pagamento {$pagamento->id} não pode ser confirmado automaticamente no estado '{$pagamento->estado}'. Requer reconciliação manual."
                        );
                    }

                    if (
                        ! $reconciliacaoManual
                        && $pagamento->expira_em !== null
                        && $pagamento->expira_em->isPast()
                    ) {
                        throw new DomainException(
                            "A referência do pagamento {$pagamento->id} expirou. A confirmação exige reconciliação manual."
                        );
                    }

                    $this->validarValorRecebido($pagamento, $valorRecebido);

                    $subscricao = $pagamento->subscricao()->with('plano')->lockForUpdate()->firstOrFail();

                    // Uma referência de renovação deixa de ser válida quando a
                    // renovação automática foi cancelada. A verificação sob lock
                    // fecha a corrida entre o cancelamento e um webhook em curso.
                    // Exceção: a confirmação MANUAL (operador autorizado, com
                    // comprovativo do recebimento) aplica o pagamento mesmo com a
                    // renovação cancelada — o dinheiro foi realmente recebido e não
                    // pode ficar sem forma de ser aplicado. A via automática mantém a regra.
                    if (
                        $confirmadoPor === null
                        && $subscricao->estado === 'ativa'
                        && ! $subscricao->renovacao_automatica
                    ) {
                        throw new DomainException(
                            "A renovação da subscrição {$subscricao->id} foi cancelada; o pagamento pendente não pode ativá-la."
                        );
                    }

                    // Lock na empresa: dois pagamentos da mesma empresa confirmados em
                    // paralelo leriam o mesmo subscricao_expira_em e um sobrescreveria o
                    // outro (perda de dias pagos).
                    $empresa = Empresa::query()->lockForUpdate()->findOrFail($subscricao->empresa_id);
                    $agora = now();

                    $base = $agora;
                    if ($empresa->estado_subscricao === 'ativa' && $empresa->subscricao_expira_em?->isFuture()) {
                        $base = $empresa->subscricao_expira_em;
                    }
                    $terminaEm = $base->copy()->addDays($subscricao->periodo_dias ?? $subscricao->plano->periodo_dias);

                    $pagamento->update([
                        'estado' => 'confirmado',
                        'confirmado_em' => $agora,
                        'confirmado_por' => $confirmadoPor?->id,
                        'payload_bruto' => $payloadBruto ?: $pagamento->payload_bruto,
                    ]);

                    $subscricao->update([
                        'estado' => 'ativa',
                        'inicio_em' => $subscricao->inicio_em ?? $agora,
                        'termina_em' => $terminaEm,
                        // Reativada (ex.: confirmação manual após cancelamento pela rotina):
                        // deixa de constar como cancelada, salvo se a renovação foi cancelada.
                        'cancelada_em' => $subscricao->renovacao_automatica ? null : $subscricao->cancelada_em,
                    ]);

                    // Uma empresa só tem uma subscrição ativa de cada vez
                    // (mudança de plano): as anteriores ficam encerradas.
                    Subscricao::query()
                        ->where('empresa_id', $empresa->id)
                        ->where('estado', 'ativa')
                        ->where('id', '!=', $subscricao->id)
                        ->update(['estado' => 'expirada']);

                    $this->tenantService->ativar($empresa, $terminaEm);

                    // O pacote pago define os serviços da empresa. Os que ficam
                    // de fora são desativados, nunca apagados. Planos sem
                    // 'servicos' (ex.: antigos) não alteram nada.
                    // Snapshot da compra; subscrições antigas, sem snapshot, usam o plano.
                    $servicosContratados = $subscricao->servicos ?? $subscricao->plano->servicos;

                    // Só aplica se a lista tiver pelo menos um serviço conhecido:
                    // definirServicos() recusa uma lista final vazia, e isso faria
                    // falhar (e reverter) a confirmação de um pagamento já recebido.
                    if (! empty($servicosContratados) && Servico::comDependencias($servicosContratados) !== []) {
                        $empresa->definirServicos($servicosContratados);
                    }

                    Log::info('Pagamento confirmado e subscrição ativada', [
                        'pagamento_id' => $pagamento->id,
                        'empresa_id' => $empresa->id,
                        'termina_em' => $terminaEm->toDateTimeString(),
                        'confirmado_por' => $confirmadoPor?->id ? "user:{$confirmadoPor->id}" : 'gateway',
                    ]);

                    return [
                        // Relação carregada AQUI, ainda dentro do bypass: um
                        // lazy-load mais tarde seria bloqueado pela TenantScope.
                        $pagamento->fresh(['subscricao.plano']),
                        $empresa->utilizadores()->where('ativo', true)->get(),
                        [
                            'valor' => (string) $pagamento->valor,
                            'moeda' => $pagamento->moeda,
                            'termina_em' => $terminaEm->format('d/m/Y'),
                        ],
                    ];
                });

                // Depois do commit: uma falha de e-mail NUNCA desfaz um
                // pagamento já recebido e ativado.
                if ($aviso !== null) {
                    $this->notificarConfirmacao($destinatarios, $aviso);
                }

                return $resultado;
            });
        } catch (Throwable $e) {
            Log::error('Falha ao confirmar pagamento', [
                'pagamento_id' => $pagamento->id,
                'erro_tipo' => get_class($e),
            ]);

            throw $e;
        }
    }

    /**
     * Lança exceção — em vez de devolver null — de propósito: um webhook
     * para uma referência desconhecida é uma situação anómala que deve
     * ficar registada, nunca ser ignorada silenciosamente.
     *
     * @throws GatewayPagamentoException
     */
    public function localizarPorReferencia(string $referenciaExterna): Pagamento
    {
        $pagamento = $this->tenantManager->semTenant(
            fn () => Pagamento::where('referencia_externa', $referenciaExterna)->first()
        );

        if (! $pagamento) {
            throw GatewayPagamentoException::pagamentoNaoEncontrado($referenciaExterna);
        }

        return $pagamento;
    }

    /**
     * Exige correspondência exata entre o valor recebido e o valor devido.
     * Os montantes são comparados em unidades menores, nunca com float.
     */
    protected function validarValorRecebido(Pagamento $pagamento, ?string $valorRecebido): void
    {
        if ($valorRecebido === null || trim($valorRecebido) === '') {
            return;
        }

        $recebido = $this->paraUnidadesMenores($valorRecebido, 'valor recebido');
        $devido = $this->paraUnidadesMenores((string) $pagamento->valor, 'valor devido');

        if ($recebido !== $devido) {
            throw new DomainException(
                "Valor recebido ({$valorRecebido}) diferente do devido ({$pagamento->valor}) no pagamento {$pagamento->id}."
            );
        }
    }

    /**
     * Converte um montante decimal positivo em unidades menores (2 casas).
     * Rejeita notação científica, separador ambíguo, negativos e mais de
     * duas casas decimais para evitar arredondamentos silenciosos.
     */
    private function paraUnidadesMenores(string $valor, string $campo): int
    {
        $valor = trim($valor);

        if (! preg_match('/^\\d+(?:\\.\\d{1,2})?$/', $valor)) {
            throw new DomainException("Formato inválido para {$campo}.");
        }

        [$inteiro, $decimal] = array_pad(explode('.', $valor, 2), 2, '');
        $inteiro = ltrim($inteiro, '0');
        $inteiro = $inteiro === '' ? '0' : $inteiro;
        $decimal = str_pad($decimal, 2, '0');

        // Os valores da coluna DECIMAL(12,2) cabem em inteiro de 64 bits.
        if (strlen($inteiro) > 10) {
            throw new DomainException("Valor fora do intervalo permitido para {$campo}.");
        }

        return ((int) $inteiro * 100) + (int) $decimal;
    }

    /**
     * @param  Collection<int, User>  $destinatarios
     * @param  array{valor: string, moeda: string, termina_em: string}  $aviso
     */
    protected function notificarConfirmacao(Collection $destinatarios, array $aviso): void
    {
        foreach ($destinatarios as $utilizador) {
            try {
                $utilizador->notify(new PagamentoConfirmadoNotification(
                    $aviso['valor'],
                    $aviso['moeda'],
                    $aviso['termina_em'],
                ));
            } catch (Throwable $e) {
                Log::warning('Pagamento confirmado, mas a notificação falhou', [
                    'utilizador_id' => $utilizador->id,
                    'erro_tipo' => get_class($e),
                ]);
            }
        }
    }
}
