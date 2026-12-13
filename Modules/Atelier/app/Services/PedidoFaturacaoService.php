<?php

namespace Modules\Atelier\Services;

use Illuminate\Support\Facades\DB;
use Modules\Atelier\Exceptions\PedidoException;
use Modules\Atelier\Models\Pedido;
use Modules\Faturacao\Contracts\FaturacaoGateway;
use Modules\Faturacao\Models\Fatura;
use Modules\Faturacao\Models\Recibo;
use Modules\Faturacao\Support\Dinheiro;
use Throwable;

/**
 * A ponte entre o Atelier e o motor fiscal do Faturacao.
 *
 * - O SINAL vira um Recibo com fatura_id nulo (uma proforma não é documento
 *   fiscal AGT, não entra na cadeia de numeração/hash).
 * - A fatura final é sempre criada como RASCUNHO; a emissão fica no ecrã
 *   normal de faturas do módulo Faturacao.
 * - Toda a emissão de documentos passa pelo FaturacaoGateway (contrato público único).
 * - Cada operação relê o Pedido com lock: um duplo clique não emite dois
 *   recibos nem gera duas faturas finais.
 * - Um pedido CANCELADO nunca recebe sinal, fatura nem pagamento novos; o
 *   sinal só se regista enquanto o pedido não está entregue/cancelado.
 */
class PedidoFaturacaoService
{
    protected FaturacaoGateway $faturacao;

    public function __construct(FaturacaoGateway $faturacao)
    {
        $this->faturacao = $faturacao;
    }

    /**
     * @throws PedidoException|Throwable
     */
    public function registarSinal(Pedido $pedido, string|int $valor, string $meioPagamento): never
    {
        throw new PedidoException(
            'O registo de sinal está bloqueado: o adiantamento tem de ser facturado como FA e o fluxo de recibo/abatimento ainda aguarda validação AGT.'
        );
    }

    /**
     * Rascunho da fatura final: uma linha para o serviço/peça (taxa guardada
     * no pedido, nunca a "atual" da config) e uma por material cobrado.
     *
     * @throws PedidoException
     */
    public function gerarFaturaFinalRascunho(Pedido $pedido, ?string $observacoes = null): Fatura
    {
        return DB::transaction(function () use ($pedido, $observacoes) {
            $original = $pedido;
            $pedido = $this->bloquear($pedido);

            if ($pedido->status === 'cancelado') {
                throw new PedidoException('Não é possível gerar a fatura final de um pedido cancelado.');
            }

            if ($pedido->jaTemFaturaFinal()) {
                throw PedidoException::faturaFinalJaGerada();
            }

            $cliente = $pedido->cliente;

            if (! $cliente) {
                throw PedidoException::clienteSemDadosFaturacao();
            }

            if (! in_array($pedido->status, ['pronto_para_retirada', 'entregue'], true)) {
                throw new PedidoException('A factura final só pode ser gerada depois de o serviço estar concluído.');
            }
            if ($pedido->servico_concluido_em === null) {
                throw new PedidoException('Regista a data de conclusão do serviço antes de gerar a factura.');
            }
            if ($pedido->produto_faturacao_id === null) {
                throw new PedidoException('Associa um produto/serviço fiscal do catálogo a este pedido antes de gerar a factura.');
            }

            $produtoServico = $this->faturacao->obterProdutoFiscal(
                (int) $pedido->empresa_id,
                (int) $pedido->produto_faturacao_id,
                'S',
            );
            $dataFactoTributario = $pedido->servico_concluido_em->toDateString();

            $linhas = [[
                'produto_id' => $produtoServico->id,
                'descricao' => "{$pedido->tipoServicoRotulo()}: {$pedido->descricao}",
                'quantidade' => 1,
                'preco_unitario' => (string) $pedido->valor_orcamento,
                'taxa_iva' => (string) $produtoServico->taxa_iva,
                'tax_point_date' => $dataFactoTributario,
                'operation_type' => 'SG',
            ]];

            foreach ($pedido->materiais as $material) {
                if ($material->produto_faturacao_id === null) {
                    throw new PedidoException("Associa um produto fiscal do tipo artigo ao material «{$material->descricao}».");
                }

                $produtoMaterial = $this->faturacao->obterProdutoFiscal(
                    (int) $pedido->empresa_id,
                    (int) $material->produto_faturacao_id,
                    'P',
                );
                $linhas[] = [
                    'produto_id' => $produtoMaterial->id,
                    'descricao' => $material->descricao,
                    'quantidade' => (string) $material->quantidade,
                    'preco_unitario' => (string) $material->valor_unitario,
                    'taxa_iva' => (string) $produtoMaterial->taxa_iva,
                    'tax_point_date' => $dataFactoTributario,
                    'operation_type' => 'TB',
                ];
            }

            $fatura = $this->faturacao->criarRascunho($pedido->empresa, $cliente, $linhas, $observacoes);

            $pedido->update(['fatura_id' => $fatura->id]);

            $original->setRawAttributes($pedido->getAttributes(), true);

            return $fatura;
        });
    }

    /**
     * Recebimento do saldo = valor_total da fatura JÁ EMITIDA menos o sinal.
     * Usa a fatura como fonte de verdade (evita diferenças de cêntimos).
     *
     * @throws PedidoException|Throwable
     */
    public function registarPagamentoFinal(Pedido $pedido, string $meioPagamento, ?string $saftPaymentMechanism = null): Recibo
    {
        return DB::transaction(function () use ($pedido, $meioPagamento, $saftPaymentMechanism) {
            $original = $pedido;
            $pedido = $this->bloquear($pedido);

            if ($pedido->status === 'cancelado') {
                throw new PedidoException('Não é possível registar pagamentos num pedido cancelado.');
            }

            if (! $pedido->jaTemFaturaFinal()) {
                throw new PedidoException('É preciso gerar e emitir a fatura final antes de registar o pagamento do saldo.');
            }

            if ($pedido->recibo_saldo_final_id) {
                throw new PedidoException('O pagamento final deste pedido já foi registado.');
            }

            $fatura = Fatura::withoutGlobalScopes()
                ->where('empresa_id', $pedido->empresa_id)
                ->findOrFail($pedido->fatura_id);

            if (! $fatura->estaEmitido()) {
                throw new PedidoException('A fatura final ainda não foi emitida — emite-a no módulo Faturação antes de registar o pagamento.');
            }

            // O sinal legado é um RC sem fatura/FA associada. Não pode ser
            // subtraído manualmente: o saldo oficial da FT só reconhece recibos,
            // notas e abatimentos registados no módulo Faturação. Até existir
            // migração suportada FA→FT, bloquear em vez de emitir um recibo
            // inferior ao saldo fiscal realmente em aberto.
            if ($pedido->recibo_sinal_id !== null) {
                throw new PedidoException('Este pedido tem um sinal legado sem associação fiscal a uma FA. O pagamento final fica bloqueado até o fluxo de adiantamento e abatimento estar disponível.');
            }

            $saldo = $this->faturacao->saldoEmCentimos($fatura);

            if ($saldo <= 0) {
                throw PedidoException::valorInvalido();
            }

            $recibo = $this->faturacao->emitirRecibo(
                (int) $pedido->empresa_id,
                (int) $pedido->cliente_id,
                Dinheiro::formatar($saldo),
                $meioPagamento,
                'atelier:pedido:'.$pedido->id.':pagamento-final',
                (int) $fatura->id,
                $saftPaymentMechanism,
            );

            $pedido->update(['recibo_saldo_final_id' => $recibo->id]);

            $original->setRawAttributes($pedido->getAttributes(), true);

            return $recibo;
        });
    }

    protected function bloquear(Pedido $pedido): Pedido
    {
        return Pedido::withoutGlobalScopes()
            ->where('empresa_id', $pedido->empresa_id)
            ->lockForUpdate()
            ->findOrFail($pedido->id);
    }
}
