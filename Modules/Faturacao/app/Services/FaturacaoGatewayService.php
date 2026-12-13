<?php

namespace Modules\Faturacao\Services;

use Modules\Core\Models\Empresa;
use Modules\Faturacao\Contracts\FaturacaoGateway;
use Modules\Faturacao\Models\Cliente;
use Modules\Faturacao\Models\Fatura;
use Modules\Faturacao\Models\Produto;
use Modules\Faturacao\Models\Recibo;

/**
 * Fachada estável para os módulos consumidores da Faturação.
 * Não contém regras fiscais: delega sempre nos serviços de domínio oficiais.
 */
class FaturacaoGatewayService implements FaturacaoGateway
{
    public function __construct(
        protected FaturaService $faturas,
        protected ReciboService $recibos,
        protected AbatimentoAdiantamentoService $abatimentos,
    ) {}

    public function criarRascunho(
        Empresa $empresa,
        Cliente $cliente,
        array $linhas,
        ?string $observacoes = null,
    ): Fatura {
        return $this->faturas->criarRascunho($empresa, $cliente, $linhas, $observacoes);
    }

    public function criarRascunhoAdiantamento(
        Empresa $empresa,
        Cliente $cliente,
        array $linhas,
        ?string $observacoes = null,
    ): Fatura {
        return $this->faturas->criarRascunhoAdiantamento($empresa, $cliente, $linhas, $observacoes);
    }

    public function obterProdutoFiscal(int $empresaId, int $produtoId, string $tipoEsperado): Produto
    {
        if (! in_array($tipoEsperado, ['P', 'S', 'O', 'E', 'I'], true)) {
            throw new \InvalidArgumentException('Tipo de produto SAF-T inválido.');
        }

        $produto = Produto::withoutGlobalScopes()
            ->where('empresa_id', $empresaId)
            ->whereNull('deleted_at')
            ->where('ativo', true)
            ->findOrFail($produtoId);

        if ($produto->saft_product_type !== $tipoEsperado
            || trim((string) $produto->saft_product_number_code) === '') {
            throw new \DomainException("O produto {$produto->id} não tem a classificação SAF-T {$tipoEsperado} completa.");
        }

        $taxa = number_format((float) $produto->taxa_iva, 2, '.', '');
        $taxasPermitidas = array_map(
            fn ($valor) => number_format((float) $valor, 2, '.', ''),
            (array) config('faturacao.taxas_iva_permitidas', []),
        );
        if ((float) $taxa <= 0 || ! in_array($taxa, $taxasPermitidas, true)) {
            throw new \DomainException("O produto {$produto->id} tem taxa não suportada pelo fluxo fiscal integrado; produtos isentos exigem fundamento fiscal explícito por linha.");
        }

        return $produto;
    }

    public function emitirRegularizacao(
        int $empresaId,
        int $clienteId,
        string|int $valor,
        string $meioPagamento,
        string $chaveIdempotencia,
        int $faturaId,
        ?string $saftPaymentMechanism = null,
    ): Recibo {
        return $this->recibos->emitirRegularizacao($empresaId, $clienteId, $valor, $meioPagamento, $faturaId, $saftPaymentMechanism, $chaveIdempotencia);
    }

    public function emitirFatura(Fatura $fatura): Fatura
    {
        return $this->faturas->emitir($fatura);
    }

    public function emitirRecibo(
        int $empresaId,
        int $clienteId,
        string|int|null $valor,
        string $meioPagamento,
        string $chaveIdempotencia,
        ?int $faturaId = null,
        ?string $saftPaymentMechanism = null,
    ): Recibo {
        return $this->recibos->emitir($empresaId, $clienteId, $valor, $meioPagamento, $faturaId, $saftPaymentMechanism, $chaveIdempotencia);
    }

    public function abaterAdiantamento(
        int $empresaId,
        int $faturaAdiantamentoId,
        int $faturaFinalId,
        string|int $valor,
        string $chave,
    ): array {
        return $this->abatimentos->abater($empresaId, $faturaAdiantamentoId, $faturaFinalId, $valor, $chave);
    }

    public function disponivelAdiantamentoCentimos(Fatura $adiantamento): int
    {
        return $this->abatimentos->disponivelCentimos($adiantamento);
    }

    public function saldoEmCentimos(Fatura $fatura): int
    {
        return $this->recibos->saldoEmCentimos($fatura);
    }

    public function resumoDaFatura(Fatura $fatura): array
    {
        return $this->recibos->resumoDaFatura($fatura);
    }
}
