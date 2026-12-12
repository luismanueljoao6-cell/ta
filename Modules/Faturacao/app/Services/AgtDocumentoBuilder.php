<?php

namespace Modules\Faturacao\Services;

use InvalidArgumentException;
use Modules\Faturacao\Exceptions\AgtException;
use Modules\Faturacao\Exceptions\AssinaturaFiscalException;
use Modules\Faturacao\Models\AgtSubmissao;
use Modules\Faturacao\Models\Fatura;
use Modules\Faturacao\Models\NotaCreditoDebito;
use Modules\Faturacao\Models\Produto;
use Modules\Faturacao\Models\Recibo;
use Modules\Faturacao\Support\Dinheiro;
use Modules\Faturacao\Support\Jws;
use Modules\Faturacao\Support\NumeroJson;
use Modules\Faturacao\Support\ValidacaoLinhas;

/**
 * Monta o objecto "document" do serviço registarFactura da AGT a partir de um
 * documento emitido. Os campos que entram na assinatura (número, datas,
 * cliente, totais) são copiados do próprio JWS guardado no documento — assim
 * o que se envia é, por construção, igual ao que foi assinado, mesmo que o
 * cliente tenha sido editado depois.
 */
class AgtDocumentoBuilder
{
    /** @return array<string, mixed> */
    public function construir(Fatura|NotaCreditoDebito|Recibo $documento): array
    {
        $assinatura = (string) $documento->hash;

        // Nunca confiar apenas no payload descodificado: validar RS256 antes
        // de qualquer documento entrar num pedido à AGT. A chave genérica de
        // desenvolvimento/testes não é aceite nesta fronteira.
        try {
            $servicoAssinatura = app(AssinaturaFiscalService::class);
            $versaoDocumento = (int) $documento->chave_versao;
            $chavePublica = $servicoAssinatura->chavePublicaDaVersao((int) $documento->empresa_id, $versaoDocumento);

            if (! is_string($chavePublica) || $chavePublica === '') {
                throw AgtException::configuracaoInvalida("não existe chave pública arquivada para a empresa e versão {$versaoDocumento} do documento {$documento->numero_documento}; o envio foi bloqueado. Documentos antigos sem arquivo histórico exigem recuperação da chave original.");
            }

            $payload = (string) Jws::payload($assinatura);

            if (! $servicoAssinatura->verificarComPem($payload, $assinatura, $chavePublica)) {
                throw AgtException::configuracaoInvalida("a assinatura criptográfica do documento {$documento->numero_documento} é inválida ou foi adulterada.");
            }

            $payloadEsperado = $documento->construirStringParaAssinar();

            if (! hash_equals($payloadEsperado, $payload)) {
                throw AgtException::configuracaoInvalida("os dados fiscais persistidos do documento {$documento->numero_documento} divergem do payload originalmente assinado.");
            }
        } catch (AssinaturaFiscalException|InvalidArgumentException $e) {
            throw AgtException::configuracaoInvalida("não foi possível verificar a assinatura do documento {$documento->numero_documento}: ".$e->getMessage());
        }

        $assinado = json_decode((string) $payload, true);

        if (! is_array($assinado) || ! isset($assinado['documentTotals'])) {
            throw AgtException::configuracaoInvalida("o documento {$documento->numero_documento} não contém um payload fiscal JWS válido.");
        }

        if (($documento->moeda ?? 'AOA') !== 'AOA') {
            throw AgtException::configuracaoInvalida("o documento {$documento->numero_documento} não está em AOA; facturas em divisa ainda não são suportadas.");
        }

        // Correção de um documento rejeitado pela AGT: é um documento NOVO (número novo, regra E46)
        // com documentStatus "C" e o número do documento rejeitado em rejectedDocumentNo.
        $rejeitado = $documento->getAttribute('rejeitado_documento_no');
        $correcao = is_string($rejeitado) && $rejeitado !== '' ? ['rejectedDocumentNo' => $rejeitado] : [];

        if ($correcao !== []) {
            $original = Fatura::withoutGlobalScopes()
                ->where('empresa_id', $documento->empresa_id)
                ->where('numero_documento', $rejeitado)
                ->where('estado', 'emitida')
                ->first();

            $submissaoOriginal = $original
                ? AgtSubmissao::query()
                    ->where('empresa_id', $documento->empresa_id)
                    ->where('documento_type', Fatura::class)
                    ->where('documento_id', $original->id)
                    ->where('documento_no', $rejeitado)
                    ->whereIn('estado', [AgtSubmissao::INVALIDO, AgtSubmissao::REJEITADO])
                    ->first()
                : null;

            if (! $original || ! $submissaoOriginal) {
                throw AgtException::configuracaoInvalida("a correção {$documento->numero_documento} não pode ser enviada: o documento de origem não existe como factura emitida da mesma empresa ou a AGT não o marcou como inválido/rejeitado.");
            }
        }

        $resultado = [
            'documentNo' => $assinado['documentNo'],
            'documentStatus' => $correcao === [] ? 'N' : 'C',
            ...$correcao,
            'jwsDocumentSignature' => $assinatura,
            'documentDate' => $assinado['documentDate'],
            'documentType' => $assinado['documentType'],
            'systemEntryDate' => $documento->data_hora_sistema->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            'customerTaxID' => $assinado['customerTaxID'],
            'customerCountry' => $assinado['customerCountry'],
            'companyName' => $assinado['companyName'],
        ];

        if ($documento instanceof Recibo) {
            // Neste módulo, apenas RG tem payload paymentReceipt implementado e condicionado a HML.
            // RC permanece bloqueado pela divergência de schema; AR ainda não tem fluxo de emissão.
            if ($documento->tipoDocumentoFiscal() !== 'RG') {
                throw AgtException::configuracaoInvalida("o recibo {$documento->numero_documento} usa o tipo {$documento->tipoDocumentoFiscal()}, sem mapeamento paymentReceipt confirmado neste módulo.");
            }

            $resultado['paymentReceipt'] = $this->recibo($documento, $assinado['documentTotals']);
        } else {
            $resultado['lines'] = $this->linhas($documento);
        }

        $resultado['documentTotals'] = [
            'taxPayable' => $this->numero($assinado['documentTotals']['taxPayable']),
            'netTotal' => $this->numero($assinado['documentTotals']['netTotal']),
            'grossTotal' => $this->numero($assinado['documentTotals']['grossTotal']),
        ];

        return $resultado;
    }

    /** @return array<int, array<string, mixed>> */
    protected function linhas(Fatura|NotaCreditoDebito $documento): array
    {
        $ehNotaCredito = $documento instanceof NotaCreditoDebito && $documento->tipo === 'credito';
        // Nota de débito: não liquida IVA (faturacao.nota_debito_liquida_iva); as linhas seguem sem
        // bloco "taxes". CONFIRMAR em homologação que a AGT aceita linhas sem esse bloco.
        $semImposto = $documento instanceof NotaCreditoDebito
            && $documento->tipo === 'debito'
            && ! config('faturacao.nota_debito_liquida_iva', false);
        $referencia = null;

        if ($documento instanceof NotaCreditoDebito) {
            $original = $documento->fatura_id ? $this->fatura($documento->empresa_id, $documento->fatura_id) : null;

            if ($ehNotaCredito && ! $original) {
                throw AgtException::configuracaoInvalida("a nota de crédito {$documento->numero_documento} não refere a fatura original (regra E13 da AGT).");
            }

            if ($original) {
                $referencia = ['reference' => (string) $original->numero_documento, 'reason' => mb_substr((string) $documento->motivo, 0, 60)];
            }
        }

        $linhas = [];

        foreach ($documento->linhas()->get() as $indice => $linha) {
            $produto = ($linha->produto_id ?? null) ? Produto::withoutGlobalScopes()->where('empresa_id', $documento->empresa_id)->find($linha->produto_id) : null;
            $valor = NumeroJson::deCentimos(Dinheiro::centimos($linha->valor_sem_iva));

            $precoBase = $linha->preco_unitario_base ?? $linha->preco_unitario;
            $descontoUnitario = max(0, Dinheiro::centimos($precoBase) - Dinheiro::centimos($linha->preco_unitario));
            $descontoTotal = intdiv(
                $descontoUnitario * Dinheiro::milesimos((string) $linha->quantidade) + 500,
                1000,
            );

            // Documentos históricos podem ter sido emitidos antes da validação
            // exigir operation_type. Não enviar esses produtos como SG por omissão.
            if (! empty($linha->produto_id)
                && (! is_string($linha->operation_type) || trim($linha->operation_type) === '')) {
                throw AgtException::configuracaoInvalida('a linha '.($indice + 1)." do documento {$documento->numero_documento} está ligada a um produto sem classificação AGT explícita; o envio foi bloqueado.");
            }

            $item = [
                'lineNumber' => $indice + 1,
                'operationType' => $this->tipoOperacao($linha->operation_type ?? null),
                'productCode' => mb_substr((string) ($produto?->codigo ?: (($linha->produto_id ?? null) ? 'P'.$linha->produto_id : 'SERVICO')), 0, 60),
                'productDescription' => mb_substr((string) $linha->descricao, 0, 200),
                'quantity' => NumeroJson::deDecimal((string) $linha->quantidade),
                'unitOfMeasure' => mb_substr(strtoupper((string) ($produto?->unidade ?: config('faturacao.agt.unidade_padrao', 'UN'))), 0, 20),
                'unitPriceBase' => NumeroJson::deDecimal((string) $precoBase),
                'unitPrice' => NumeroJson::deDecimal((string) $linha->preco_unitario),
            ];

            if ($referencia !== null) {
                $item['referenceInfo'] = $referencia;
            }

            // Nota de crédito a débito; os restantes documentos a crédito (regras E16/E17).
            $item[$ehNotaCredito ? 'debitAmount' : 'creditAmount'] = $valor;

            $impostos = $this->impostos($documento, $linha, $semImposto);

            if ($impostos !== []) {
                $item['taxes'] = $impostos;
            }

            $item['settlementAmount'] = NumeroJson::deCentimos($descontoTotal);

            $linhas[] = $item;
        }

        return $linhas;
    }

    /**
     * @param  array<string, mixed>  $totais  documentTotals assinado
     * @return array<string, mixed>
     */
    protected function recibo(Recibo $documento, array $totais): array
    {
        $tipo = $documento->tipoDocumentoFiscal();

        if (! config('faturacao.agt.rg_alocacao_homologada')) {
            throw AgtException::configuracaoInvalida('a alocação fiscal de recibos RG ainda não foi homologada em HML; a submissão foi bloqueada.');
        }

        if ($documento->tipoDocumentoFiscal() !== 'RG') {
            throw AgtException::configuracaoInvalida("o tipo {$documento->tipoDocumentoFiscal()} ainda não tem um mapeamento paymentReceipt implementado neste módulo.");
        }

        $fatura = $documento->fatura_id ? $this->fatura($documento->empresa_id, $documento->fatura_id) : null;

        if (! $fatura) {
            throw AgtException::configuracaoInvalida("o recibo {$documento->numero_documento} não refere uma factura; recibos de adiantamento ainda não são suportados.");
        }

        $alocacoes = $documento->alocacoes_fiscais;

        if (! is_array($alocacoes) || $alocacoes === []) {
            throw AgtException::configuracaoInvalida("o recibo {$tipo} {$documento->numero_documento} não tem snapshot imutável de alocação por linha; a submissão foi bloqueada.");
        }

        $numeroOrigem = (string) $fatura->numero_documento;
        $dataOrigem = $fatura->data_emissao->format('Y-m-d');
        $linhasOrigem = $fatura->linhas()->get()->values();
        $numeroLinhas = $linhasOrigem->count();
        $linhasVistas = [];
        $somaLiquida = 0;
        $somaImposto = 0;
        $somaBruta = 0;
        $sourceDocuments = [];

        foreach ($alocacoes as $alocacao) {
            if (! is_array($alocacao)) {
                throw AgtException::configuracaoInvalida("o recibo {$tipo} {$documento->numero_documento} contém uma alocação inválida.");
            }

            $lineNo = filter_var($alocacao['lineNo'] ?? null, FILTER_VALIDATE_INT);
            $origem = $alocacao['sourceDocumentNo'] ?? null;
            $data = $alocacao['sourceDocumentDate'] ?? null;
            $valorLiquido = $alocacao['valor_sem_iva_centimos'] ?? null;
            $valorImposto = $alocacao['valor_iva_centimos'] ?? null;
            $valorBruto = $alocacao['valor_total_centimos'] ?? null;

            if (
                $lineNo === false || $lineNo < 1 || $lineNo > $numeroLinhas
                || isset($linhasVistas[$lineNo])
                || $origem !== $numeroOrigem
                || $data !== $dataOrigem
                || ! is_int($valorLiquido) || $valorLiquido < 0
                || ! is_int($valorImposto) || $valorImposto < 0
                || ! is_int($valorBruto) || $valorBruto !== $valorLiquido + $valorImposto
                || $valorLiquido > Dinheiro::centimos($linhasOrigem[$lineNo - 1]->valor_sem_iva)
                || $valorImposto > Dinheiro::centimos($linhasOrigem[$lineNo - 1]->valor_iva)
                || $valorBruto > Dinheiro::centimos($linhasOrigem[$lineNo - 1]->valor_total)
                || $valorLiquido > PHP_INT_MAX - $somaLiquida
                || $valorImposto > PHP_INT_MAX - $somaImposto
                || $valorBruto > PHP_INT_MAX - $somaBruta
            ) {
                throw AgtException::configuracaoInvalida("o recibo {$tipo} {$documento->numero_documento} contém referências ou montantes fiscais de linha inválidos.");
            }

            $linhasVistas[$lineNo] = true;
            $somaLiquida += $valorLiquido;
            $somaImposto += $valorImposto;
            $somaBruta += $valorBruto;
            $sourceDocuments[] = [
                'lineNo' => $lineNo,
                'sourceDocumentID' => [
                    'OriginatingON' => $numeroOrigem,
                    'documentDate' => $dataOrigem,
                ],
                'creditAmount' => NumeroJson::deCentimos($valorLiquido),
            ];
        }

        if (count($linhasVistas) !== $numeroLinhas) {
            throw AgtException::configuracaoInvalida("o recibo {$tipo} {$documento->numero_documento} não contém uma alocação para cada linha da factura de origem.");
        }

        usort($sourceDocuments, fn (array $a, array $b): int => $a['lineNo'] <=> $b['lineNo']);

        $liquidoAssinado = Dinheiro::centimos((string) $totais['netTotal']);
        $impostoAssinado = Dinheiro::centimos((string) $totais['taxPayable']);
        $brutoAssinado = Dinheiro::centimos((string) $totais['grossTotal']);

        if (
            $somaLiquida !== $liquidoAssinado
            || $somaImposto !== $impostoAssinado
            || $somaBruta !== $brutoAssinado
            || $somaBruta !== Dinheiro::centimos($documento->valor)
        ) {
            throw AgtException::configuracaoInvalida("as alocações fiscais do recibo {$tipo} {$documento->numero_documento} não reconciliam base, IVA e bruto com o documento assinado.");
        }

        return ['sourceDocuments' => $sourceDocuments];
    }

    protected function fatura(int $empresaId, int $faturaId): ?Fatura
    {
        return Fatura::withoutGlobalScopes()->where('empresa_id', $empresaId)->find($faturaId);
    }

    /**
     * Impostos da linha.
     *  - Nota de débito sem imposto: por omissão a linha segue SEM bloco "taxes" (CONFIRMAR em
     *    homologação que a AGT o aceita); com `agt.nd_codigo_nao_sujeicao` segue como não sujeita
     *    (taxType NS + taxExemptionCode).
     *  - Linha a 0% (isenta ou não sujeita): tem de ter motivo de isenção; segue como IVA/ISE ou NS,
     *    sempre com taxExemptionCode (Anexo 6.4).
     *
     * @return array<int, array<string, mixed>>
     */
    protected function impostos(Fatura|NotaCreditoDebito $documento, object $linha, bool $debitoSemImposto): array
    {
        $taxa = (string) $linha->taxa_iva;

        if ($debitoSemImposto) {
            if (Dinheiro::centimos($linha->valor_iva) !== 0 || Dinheiro::centimos($linha->taxa_iva) !== 0) {
                throw AgtException::configuracaoInvalida("a nota de débito {$documento->numero_documento} liquida IVA, o que não é permitido.");
            }

            $codigo = strtoupper(trim((string) config('faturacao.agt.nd_codigo_nao_sujeicao')));

            return $codigo === '' ? [] : [$this->impostoIsento('NS', $this->codigoNaoSujeicaoDebito($codigo))];
        }

        if ((float) $taxa == 0.0) {
            [$tipo, $codigo] = $this->motivoDeIsencao((string) ($linha->motivo_isencao ?? ''), (string) $documento->numero_documento);

            return [$this->impostoIsento($tipo, $codigo)];
        }

        return [[
            'taxType' => 'IVA',
            'taxCountryRegion' => 'AO',
            'taxCode' => $this->codigoImposto($taxa),
            'taxPercentage' => NumeroJson::deDecimal($taxa),
            'taxContribution' => NumeroJson::deCentimos(Dinheiro::centimos($linha->valor_iva)),
        ]];
    }

    protected function tipoOperacao(mixed $valor): string
    {
        $tipo = strtoupper(trim((string) ($valor ?: config('faturacao.agt.operation_type_padrao', 'SG'))));

        if (! in_array($tipo, ValidacaoLinhas::TIPOS_OPERACAO_AGT, true)) {
            throw AgtException::configuracaoInvalida("tipo de operação AGT '{$tipo}' inválido na linha do documento.");
        }

        return $tipo;
    }

    /** @return array<string, mixed> */
    protected function impostoIsento(string $tipo, string $codigo): array
    {
        $imposto = ['taxType' => $tipo === 'NS' ? 'NS' : 'IVA', 'taxCountryRegion' => 'AO'];

        if ($tipo !== 'NS') {
            $imposto['taxCode'] = 'ISE';
        }

        return $imposto + [
            'taxPercentage' => NumeroJson::deCentimos(0),
            'taxContribution' => NumeroJson::deCentimos(0),
            'taxExemptionCode' => $codigo,
        ];
    }

    /** @return array{0: string, 1: string} [tipo (ISE|NS), código do motivo] */
    protected function motivoDeIsencao(string $motivo, string $numeroDocumento): array
    {
        $this->garantirTabelaDeIsencaoConfirmada();

        $codigo = strtoupper(trim($motivo));
        $entrada = ((array) config('faturacao.motivos_isencao', []))[$codigo] ?? null;

        if ($codigo === '' || ! is_array($entrada)) {
            throw AgtException::configuracaoInvalida("a linha isenta do documento {$numeroDocumento} não tem um motivo de isenção válido (config faturacao.motivos_isencao).");
        }

        $tipo = $entrada['tipo'] ?? null;

        if (! in_array($tipo, ['ISE', 'NS'], true)) {
            throw AgtException::configuracaoInvalida("o código {$codigo} não pode ser usado como motivo de isenção numa linha do documento {$numeroDocumento}.");
        }

        return [$tipo, $codigo];
    }

    protected function codigoNaoSujeicaoDebito(string $codigo): string
    {
        $this->garantirTabelaDeIsencaoConfirmada();

        $entrada = ((array) config('faturacao.motivos_isencao', []))[$codigo] ?? null;

        if (! is_array($entrada) || ($entrada['tipo'] ?? null) !== 'NS') {
            throw AgtException::configuracaoInvalida('FATURACAO_AGT_ND_CODIGO_NS tem de ser um código de não sujeição (tipo NS) da tabela faturacao.motivos_isencao (Anexo 6.4).');
        }

        return $codigo;
    }

    /** Nada de códigos por confirmar a caminho da AGT. */
    protected function garantirTabelaDeIsencaoConfirmada(): void
    {
        if (! config('faturacao.motivos_isencao_confirmados')) {
            throw AgtException::configuracaoInvalida('a tabela de motivos de isenção ainda não foi confirmada contra o Anexo 6.4 (FATURACAO_MOTIVOS_ISENCAO_CONFIRMADOS=true).');
        }
    }

    protected function codigoImposto(string $taxa): string
    {
        $mapa = (array) config('faturacao.agt.codigos_taxa', []);
        $chave = number_format((float) $taxa, 2, '.', '');

        return $mapa[$chave] ?? throw AgtException::configuracaoInvalida("a taxa de IVA {$chave}% não tem código AGT (config faturacao.agt.codigos_taxa).");
    }

    protected function numero(mixed $valor): NumeroJson
    {
        // O valor vem do JSON JWS já verificado; json_decode devolve floats
        // para decimais. A representação decimal textual é novamente validada
        // por Dinheiro, sem fazer operações monetárias em ponto flutuante.
        return NumeroJson::deCentimos(Dinheiro::centimos((string) $valor));
    }
}
