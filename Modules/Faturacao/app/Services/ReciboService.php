<?php

namespace Modules\Faturacao\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Faturacao\Models\Cliente;
use Modules\Faturacao\Models\Fatura;
use Modules\Faturacao\Models\NotaCreditoDebito;
use Modules\Faturacao\Models\Recibo;
use Modules\Faturacao\Support\Dinheiro;
use Modules\Faturacao\Support\GuardaEmissao;
use Modules\Faturacao\Support\SafTPaymentMechanism;
use Modules\Faturacao\Support\SnapshotFiscalDocumento;
use Throwable;

/**
 * Caminho ÚNICO de emissão de Recibos (Atelier, EstudioMusica e qualquer
 * módulo futuro). Numeração sem lacunas + cadeia de hash + assinatura, tudo
 * numa transação, com os mesmos cuidados do FaturaService.
 */
class ReciboService
{
    /** Valores aceites pelo contrato persistido em recibos.meio_pagamento. */
    private const MEIOS_PAGAMENTO = ['dinheiro', 'transferencia', 'multicaixa', 'outro'];

    public function __construct(
        protected NumeracaoService $numeracaoService,
        protected AssinaturaFiscalService $assinaturaFiscalService,
    ) {}

    /**
     * @param  string|int|null  $valor  em unidades monetárias; null recebe o saldo disponível da fatura
     * @param  int|null  $faturaId  nullable apenas nos fluxos legados; comunicação AGT exige documento de origem
     *
     * @throws Throwable
     */
    public function emitir(
        int $empresaId,
        int $clienteId,
        string|int|null $valor,
        string $meioPagamento,
        ?int $faturaId = null,
        ?string $saftPaymentMechanism = null,
        ?string $chaveIdempotencia = null,
    ): Recibo {
        return $this->emitirTipo('RC', $empresaId, $clienteId, $valor, $meioPagamento, $faturaId, $saftPaymentMechanism, $chaveIdempotencia);
    }

    /**
     * Recibo de regularização (RG): refere SEMPRE a factura que regulariza e segue como
     * `paymentReceipt` na comunicação AGT. Usa série própria
     * do tipo RG (com a AGT ativa, a série RG tem de estar autorizada: AgtSerieService::solicitar).
     *
     * @param  string|int  $valor  em unidades monetárias (ex.: '500.00')
     *
     * @throws Throwable
     */
    public function emitirRegularizacao(
        int $empresaId,
        int $clienteId,
        string|int $valor,
        string $meioPagamento,
        int $faturaId,
        ?string $saftPaymentMechanism = null,
        ?string $chaveIdempotencia = null,
    ): Recibo {
        return $this->emitirTipo('RG', $empresaId, $clienteId, $valor, $meioPagamento, $faturaId, $saftPaymentMechanism, $chaveIdempotencia);
    }

    /** @throws Throwable */
    protected function emitirTipo(
        string $tipo,
        int $empresaId,
        int $clienteId,
        string|int|null $valor,
        string $meioPagamento,
        ?int $faturaId,
        ?string $saftPaymentMechanism,
        ?string $chaveIdempotencia,
    ): Recibo {
        $centimos = $valor !== null ? Dinheiro::centimos($valor) : null;

        if ($centimos !== null && $centimos <= 0) {
            throw new \InvalidArgumentException('O valor do recibo tem de ser superior a zero.');
        }

        if ($chaveIdempotencia !== null
            && (strlen($chaveIdempotencia) < 8
                || strlen($chaveIdempotencia) > 100
                || ! preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{7,99}\z/D', $chaveIdempotencia))) {
            throw new \InvalidArgumentException('A chave de idempotência do recibo é inválida.');
        }

        $pedidoHash = hash('sha256', json_encode([
            'tipo' => $tipo,
            'empresa_id' => $empresaId,
            'cliente_id' => $clienteId,
            'valor_centimos' => $centimos,
            'meio_pagamento' => $meioPagamento,
            'fatura_id' => $faturaId,
            'saft_payment_mechanism' => $saftPaymentMechanism,
        ], JSON_THROW_ON_ERROR));

        try {
            return DB::transaction(function () use ($tipo, $empresaId, $clienteId, $centimos, $meioPagamento, $faturaId, $saftPaymentMechanism, $chaveIdempotencia, $pedidoHash) {
                GuardaEmissao::garantirTenant($empresaId);

                if ($chaveIdempotencia !== null) {
                    $existente = Recibo::withoutGlobalScopes()
                        ->where('empresa_id', $empresaId)
                        ->where('chave_idempotencia', $chaveIdempotencia)
                        ->first();

                    if ($existente) {
                        return $this->confirmarRepeticaoIdempotente($existente, $pedidoHash);
                    }
                }

                if (! in_array($meioPagamento, self::MEIOS_PAGAMENTO, true)) {
                    throw new \InvalidArgumentException("Meio de pagamento inválido. Valor recebido: '{$meioPagamento}'. Usa dinheiro, transferencia, multicaixa ou outro.");
                }

                // A regra vive no serviço (não só nos FormRequests): qualquer módulo que emita recibos tem a mesma garantia.
                if (! array_key_exists($meioPagamento, (array) config('faturacao.meios_pagamento', []))) {
                    throw new \InvalidArgumentException("Meio de pagamento inválido: '{$meioPagamento}'.");
                }

                if ($saftPaymentMechanism !== null
                    && ($meioPagamento !== 'multicaixa' || ! SafTPaymentMechanism::permitidoParaMulticaixa($saftPaymentMechanism))) {
                    throw new \InvalidArgumentException('O tipo de pagamento SAF-T só pode ser MB, CD ou CC para o meio Multicaixa.');
                }

                // Resolver uma única vez e congelar no recibo. Multicaixa exige escolha explícita.
                $mecanismoPagamento = $meioPagamento === 'multicaixa'
                    ? $saftPaymentMechanism
                    : ((array) config('faturacao.saft_meios_pagamento', []))[$meioPagamento] ?? null;

                if ($mecanismoPagamento !== null && (! is_string($mecanismoPagamento) || ! SafTPaymentMechanism::permitido($mecanismoPagamento))) {
                    throw new \InvalidArgumentException('O meio de pagamento não tem um código SAF-T permitido pelo XSD.');
                }

                if ($meioPagamento === 'multicaixa' && $mecanismoPagamento === null) {
                    throw new \InvalidArgumentException('Para pagamentos Multicaixa, selecciona explicitamente MB, CD ou CC.');
                }

                if ($meioPagamento !== 'multicaixa' && $mecanismoPagamento === null) {
                    throw new \DomainException("O meio de pagamento '{$meioPagamento}' não tem mapeamento SAF-T configurado.");
                }

                if ($tipo === 'RG' && $faturaId === null) {
                    throw new \InvalidArgumentException('Um recibo de regularização (RG) tem de referir a fatura que regulariza.');
                }

                // A especificação publicada e o schema vivo 2.0 da AGT divergem quanto ao payload RC.
                // Manter o tipo bloqueado até existir esclarecimento escrito ou homologação reproduzível.
                if ($tipo === 'RC' && config('faturacao.agt.ativo')) {
                    throw new \DomainException('A comunicação AGT de recibos RC permanece bloqueada: o Anexo I do Decreto Executivo 683/25 prevê paymentReceipt, mas o schema vivo 2.0 da AGT indica lines para RC. Aguardar esclarecimento oficial ou homologação; não converter RC em RG.');
                }

                if ($tipo === 'RG' && config('faturacao.agt.ativo') && ! config('faturacao.agt.rg_alocacao_homologada')) {
                    throw new \DomainException('A emissão de recibos RG com AGT activa aguarda homologação da alocação por linha em ambiente HML (FATURACAO_AGT_RG_ALOCACAO_HOMOLOGADA).');
                }

                // A guarda só se aplica a uma operação nova; repetições já emitidas foram devolvidas acima.
                GuardaEmissao::garantir($empresaId);

                $cliente = Cliente::withoutGlobalScopes()->where('empresa_id', $empresaId)->find($clienteId);

                if (! $cliente) {
                    throw new \DomainException('O cliente não pertence a esta empresa.');
                }

                $fatura = $faturaId !== null
                    ? $this->bloquearFatura($empresaId, $clienteId, $faturaId)
                    : null;

                // Reconsulta depois do lock da fatura: outra transação pode ter
                // concluído a mesma operação enquanto esta aguardava o lock.
                if ($chaveIdempotencia !== null) {
                    $existente = Recibo::withoutGlobalScopes()
                        ->where('empresa_id', $empresaId)
                        ->where('chave_idempotencia', $chaveIdempotencia)
                        ->lockForUpdate()
                        ->first();

                    if ($existente) {
                        return $this->confirmarRepeticaoIdempotente($existente, $pedidoHash);
                    }
                }

                if ($centimos === null) {
                    if ($fatura === null) {
                        throw new \InvalidArgumentException('O valor é obrigatório quando o recibo não está associado a uma fatura.');
                    }

                    $centimos = $this->saldoDisponivelDaFatura($fatura);

                    if ($centimos <= 0) {
                        throw new \DomainException('Esta fatura já não tem valor por receber.');
                    }
                } elseif ($fatura !== null) {
                    $this->validarSaldoDaFatura($fatura, $centimos);
                }

                $alocacoesFiscais = $tipo === 'RG' && config('faturacao.agt.ativo')
                    ? $this->construirAlocacoesFiscais($empresaId, (int) $faturaId, $centimos)
                    : null;

                $recibo = Recibo::create([
                    'empresa_id' => $empresaId,
                    'tipo_documento' => $tipo,
                    'serie_id' => $this->numeracaoService->obterOuCriarSerie($empresaId, $tipo)->id,
                    'cliente_id' => $clienteId,
                    'fatura_id' => $faturaId,
                    'chave_idempotencia' => $chaveIdempotencia,
                    'pedido_idempotencia_hash' => $chaveIdempotencia !== null ? $pedidoHash : null,
                    'estado' => 'rascunho',
                    'valor' => Dinheiro::formatar($centimos),
                    'moeda' => 'AOA',
                    'meio_pagamento' => $meioPagamento,
                    'saft_payment_mechanism' => $mecanismoPagamento,
                    'alocacoes_fiscais' => $alocacoesFiscais,
                ]);

                $resultado = $this->numeracaoService->proximoNumero($empresaId, $tipo);

                $hashAnterior = $this->numeracaoService->hashDoDocumentoAnterior(
                    Recibo::class,
                    $resultado['serie']->id,
                    $resultado['numero_sequencial'],
                );

                $recibo->serie_id = $resultado['serie']->id;

                // Um único instante representa a recepção do pagamento e a emissão do recibo.
                // A data SAF-T é persistida separadamente para não ser reconstruída no futuro.
                $instantePagamento = now();
                $recibo->data_pagamento = $instantePagamento->toDateString();

                $this->assinaturaFiscalService->assinarEEmitir(
                    $recibo,
                    $resultado['numero_sequencial'],
                    $resultado['numero_documento'],
                    $instantePagamento,
                    $hashAnterior,
                );

                // O snapshot é capturado depois de atribuir número/data e antes
                // da gravação do estado emitido protegido por trigger.
                $recibo->snapshot_fiscal = SnapshotFiscalDocumento::capturarRecibo($recibo);
                $recibo->save();

                Log::info('Recibo emitido', [
                    'recibo_id' => $recibo->id,
                    'numero_documento' => $recibo->numero_documento,
                    'empresa_id' => $empresaId,
                    'fatura_id' => $faturaId,
                ]);

                return Recibo::withoutGlobalScopes()->findOrFail($recibo->id);
            }, attempts: 5);
        } catch (QueryException $e) {
            if ($chaveIdempotencia !== null && $this->conflitoDeChaveIdempotencia($e)) {
                $existente = Recibo::withoutGlobalScopes()
                    ->where('empresa_id', $empresaId)
                    ->where('chave_idempotencia', $chaveIdempotencia)
                    ->first();

                if ($existente) {
                    return $this->confirmarRepeticaoIdempotente($existente, $pedidoHash);
                }
            }

            throw $e;
        } catch (Throwable $e) {
            Log::error('Falha ao emitir recibo', [
                'empresa_id' => $empresaId,
                'fatura_id' => $faturaId,
                'erro_tipo' => $e::class,
            ]);

            throw $e;
        }
    }

    /** Bloqueia a fatura antes da pesquisa idempotente para serializar repetições concorrentes. */
    protected function bloquearFatura(int $empresaId, int $clienteId, int $faturaId): Fatura
    {
        $fatura = Fatura::withoutGlobalScopes()
            ->where('empresa_id', $empresaId)
            ->lockForUpdate()
            ->find($faturaId);

        if (! $fatura || ! $fatura->estaEmitido()) {
            throw new \DomainException('A fatura tem de existir nesta empresa e estar emitida.');
        }

        if ((int) $fatura->cliente_id !== $clienteId) {
            throw new \DomainException('O cliente do recibo tem de ser o da fatura.');
        }

        return $fatura;
    }

    /** Saldo ainda disponível, em cêntimos, sob o lock da fatura. */
    protected function saldoDisponivelDaFatura(Fatura $fatura): int
    {
        [$jaRecebido, $creditado, $debitado, $abatido] = $this->recebidoECreditado(
            (int) $fatura->empresa_id,
            (int) $fatura->id,
        );

        return max(0, Dinheiro::centimos($fatura->valor_total) + $debitado - $creditado - $abatido - $jaRecebido);
    }

    /** O saldo é validado depois da pesquisa idempotente, para uma repetição não consumir saldo duas vezes. */
    protected function validarSaldoDaFatura(Fatura $fatura, int $centimos): void
    {
        if ($centimos > $this->saldoDisponivelDaFatura($fatura)) {
            throw new \DomainException('O total recebido excede o valor em dívida da fatura (já deduzidas as notas de crédito).');
        }
    }

    protected function confirmarRepeticaoIdempotente(Recibo $existente, string $pedidoHash): Recibo
    {
        if (! is_string($existente->pedido_idempotencia_hash)
            || ! hash_equals($existente->pedido_idempotencia_hash, $pedidoHash)) {
            throw new \DomainException('A chave de idempotência já foi utilizada com dados diferentes. Inicia uma nova operação para este pagamento.');
        }

        if (! $existente->estaEmitido()) {
            throw new \DomainException('A operação de recibo já existe, mas ainda não está num estado fiscal final. É necessária análise técnica.');
        }

        return $existente;
    }

    protected function conflitoDeChaveIdempotencia(QueryException $erro): bool
    {
        $mensagem = $erro->getMessage();

        return str_contains($mensagem, 'recibos_empresa_id_chave_idempotencia_uq')
            || str_contains($mensagem, 'recibos.empresa_id, recibos.chave_idempotencia');
    }

    /**
     * Congela a repartição do valor bruto recebido pelas linhas da factura.
     *
     * A base tributável e o IVA são distribuídos separadamente pelos saldos
     * remanescentes de cada linha; os cêntimos residuais são distribuídos por
     * maiores restos, com desempate estável pela ordem fiscal da factura. Enquanto não existir mapeamento por linha homologado
     * para rectificativos/abatimentos, esses cenários ficam bloqueados na AGT.
     *
     * @return array<int, array{
     *     lineNo: int,
     *     sourceDocumentNo: string,
     *     sourceDocumentDate: string,
     *     valor_sem_iva_centimos: int,
     *     valor_iva_centimos: int,
     *     valor_total_centimos: int,
     *     tax_type: string,
     *     tax_code: string,
     *     tax_exemption_code: ?string,
     *     tax_percentage: string
     * }>
     */
    protected function construirAlocacoesFiscais(int $empresaId, int $faturaId, int $valorBrutoCentimos): array
    {
        $fatura = Fatura::withoutGlobalScopes()
            ->where('empresa_id', $empresaId)
            ->with('linhas')
            ->lockForUpdate()
            ->find($faturaId);

        if (! $fatura || ! $fatura->estaEmitido()) {
            throw new \DomainException('A factura de origem do recibo tem de estar emitida na mesma empresa.');
        }

        $temRectificativos = NotaCreditoDebito::withoutGlobalScopes()
            ->where('empresa_id', $empresaId)
            ->where('fatura_id', $faturaId)
            ->where('estado', 'emitida')
            ->exists();

        $temAbatimentos = DB::table('adiantamento_abatimentos')
            ->where('empresa_id', $empresaId)
            ->where('fatura_final_id', $faturaId)
            ->exists();

        if ($temRectificativos || $temAbatimentos) {
            throw new \DomainException('A submissão AGT de recibos RG com notas de crédito/débito ou abatimentos fica bloqueada até existir alocação fiscal por linha homologada para esses documentos.');
        }

        $totalBruto = Dinheiro::centimos($fatura->valor_total);
        $totalLiquido = Dinheiro::centimos($fatura->valor_sem_iva);
        $totalImposto = Dinheiro::centimos($fatura->valor_iva);
        $linhas = $fatura->linhas->values();

        if ($totalBruto <= 0 || $valorBrutoCentimos > $totalBruto || $linhas->isEmpty()) {
            throw new \DomainException('A factura não tem linhas ou totais válidos para alocação fiscal do recibo.');
        }

        $pesosLiquidosOriginais = [];
        $pesosImpostoOriginais = [];
        $pesosBrutosOriginais = [];
        $totalLiquidoLinhas = 0;
        $totalImpostoLinhas = 0;
        $totalBrutoLinhas = 0;

        foreach ($linhas as $linha) {
            $liquidoLinha = Dinheiro::centimos($linha->valor_sem_iva);
            $impostoLinha = Dinheiro::centimos($linha->valor_iva);
            $brutoLinha = Dinheiro::centimos($linha->valor_total);

            if (
                $liquidoLinha < 0
                || $impostoLinha < 0
                || $brutoLinha !== $liquidoLinha + $impostoLinha
                || $liquidoLinha > PHP_INT_MAX - $totalLiquidoLinhas
                || $impostoLinha > PHP_INT_MAX - $totalImpostoLinhas
                || $brutoLinha > PHP_INT_MAX - $totalBrutoLinhas
            ) {
                throw new \DomainException('Uma linha da factura contém totais inválidos ou excede o limite inteiro seguro; a alocação do recibo foi bloqueada.');
            }

            $pesosLiquidosOriginais[] = $liquidoLinha;
            $pesosImpostoOriginais[] = $impostoLinha;
            $pesosBrutosOriginais[] = $brutoLinha;
            $totalLiquidoLinhas += $liquidoLinha;
            $totalImpostoLinhas += $impostoLinha;
            $totalBrutoLinhas += $brutoLinha;
        }

        if (
            $totalLiquidoLinhas !== $totalLiquido
            || $totalImpostoLinhas !== $totalImposto
            || $totalBrutoLinhas !== $totalBruto
            || $totalBruto <= 0
        ) {
            throw new \DomainException('A soma líquida, do IVA ou bruta das linhas não coincide com os totais da factura; a alocação do recibo foi bloqueada.');
        }

        $liquidosRestantes = $pesosLiquidosOriginais;
        $impostosRestantes = $pesosImpostoOriginais;
        $brutosRestantes = $pesosBrutosOriginais;
        $numeroDocumento = (string) $fatura->numero_documento;
        $dataDocumento = $fatura->data_emissao->format('Y-m-d');
        $snapshotFatura = is_array($fatura->snapshot_fiscal) ? $fatura->snapshot_fiscal : [];
        $configuracaoFiscalOrigem = is_array($snapshotFatura['configuracao_fiscal'] ?? null)
            ? $snapshotFatura['configuracao_fiscal']
            : [];

        if ($configuracaoFiscalOrigem === []) {
            throw new \DomainException('A factura de origem não contém configuração fiscal congelada para classificar Payments; emissão de recibo bloqueada.');
        }

        // A classificação permanece associada à linha original. A base líquida e o IVA
        // são distribuídos separadamente pelos saldos de cada linha; taxas e isenções
        // diferentes não são fundidas nem recebem imposto umas das outras.
        $classificacoesPorLinha = [];

        $linhasSnapshot = collect((array) ($snapshotFatura['linhas'] ?? []))->keyBy('linha_id');

        foreach ($linhas as $indice => $linha) {
            [$tipoImposto, $codigoImposto, $codigoIsencao] = app(SafTExportService::class)
                ->classificarImposto($fatura, $linha, $configuracaoFiscalOrigem);

            $linhaSnapshot = $linhasSnapshot->get($linha->id);
            $motivoSnapshot = is_array($linhaSnapshot['motivo_isencao'] ?? null)
                ? $linhaSnapshot['motivo_isencao']
                : [];
            $mencaoIsencao = $codigoIsencao !== null
                ? trim((string) ($motivoSnapshot['mencao'] ?? ''))
                : null;

            if ($codigoIsencao !== null && (mb_strlen($mencaoIsencao) < 6 || mb_strlen($mencaoIsencao) > 60)) {
                throw new \DomainException("A linha {$indice} da factura não contém a menção fiscal histórica exigida para Payments; emissão de recibo bloqueada.");
            }

            $classificacao = [
                'tax_type' => $tipoImposto,
                'tax_code' => $codigoImposto,
                'tax_exemption_code' => $codigoIsencao,
                'tax_exemption_reason' => $mencaoIsencao,
                'tax_percentage' => (string) $linha->taxa_iva,
            ];
            $classificacoesPorLinha[$indice] = $classificacao;
        }

        // Recibos anteriores têm de possuir decomposição completa por linha.
        // Dados antigos só com base líquida não são suficientes para reconstruir IVA.
        $recibosAnteriores = Recibo::withoutGlobalScopes()
            ->where('empresa_id', $empresaId)
            ->where('fatura_id', $faturaId)
            ->where('estado', 'emitido')
            ->get(['id', 'valor', 'alocacoes_fiscais']);

        $impostoAcumulado = 0;
        $brutoAcumulado = 0;

        foreach ($recibosAnteriores as $reciboAnterior) {
            $alocacoesAnteriores = $reciboAnterior->alocacoes_fiscais;

            if (! is_array($alocacoesAnteriores) || count($alocacoesAnteriores) !== count($linhas)) {
                throw new \DomainException('Já existem recibos sem alocação fiscal completa por linha; não é seguro submeter novos recibos RG para esta factura.');
            }

            $linhasAnteriores = [];
            $somaLiquidaAnterior = 0;
            $somaImpostoAnterior = 0;
            $somaBrutaAnterior = 0;

            foreach ($alocacoesAnteriores as $alocacaoAnterior) {
                if (! is_array($alocacaoAnterior)) {
                    throw new \DomainException('Existe um recibo anterior com snapshot de alocação fiscal inválido.');
                }

                $lineNo = filter_var($alocacaoAnterior['lineNo'] ?? null, FILTER_VALIDATE_INT);
                $origem = $alocacaoAnterior['sourceDocumentNo'] ?? null;
                $data = $alocacaoAnterior['sourceDocumentDate'] ?? null;
                $valorLiquidoAnterior = $alocacaoAnterior['valor_sem_iva_centimos'] ?? null;
                $valorImpostoAnterior = $alocacaoAnterior['valor_iva_centimos'] ?? null;
                $valorBrutoAnteriorLinha = $alocacaoAnterior['valor_total_centimos'] ?? null;

                if (
                    $lineNo === false || $lineNo < 1 || $lineNo > count($linhas)
                    || isset($linhasAnteriores[$lineNo])
                    || $origem !== $numeroDocumento
                    || $data !== $dataDocumento
                    || ! is_int($valorLiquidoAnterior) || $valorLiquidoAnterior < 0
                    || ! is_int($valorImpostoAnterior) || $valorImpostoAnterior < 0
                    || ! is_int($valorBrutoAnteriorLinha)
                    || $valorBrutoAnteriorLinha !== $valorLiquidoAnterior + $valorImpostoAnterior
                    || $valorLiquidoAnterior > $liquidosRestantes[$lineNo - 1]
                    || $valorImpostoAnterior > $impostosRestantes[$lineNo - 1]
                    || $valorBrutoAnteriorLinha > $brutosRestantes[$lineNo - 1]
                ) {
                    throw new \DomainException('Existe um recibo anterior com alocação fiscal incompleta, inválida ou acima do saldo da linha.');
                }

                $classificacaoAnterior = $classificacoesPorLinha[$lineNo - 1];

                if (
                    ($alocacaoAnterior['tax_type'] ?? null) !== $classificacaoAnterior['tax_type']
                    || ($alocacaoAnterior['tax_code'] ?? null) !== $classificacaoAnterior['tax_code']
                    || ($alocacaoAnterior['tax_exemption_code'] ?? null) !== $classificacaoAnterior['tax_exemption_code']
                    || ($alocacaoAnterior['tax_exemption_reason'] ?? null) !== $classificacaoAnterior['tax_exemption_reason']
                    || (string) ($alocacaoAnterior['tax_percentage'] ?? '') !== $classificacaoAnterior['tax_percentage']
                ) {
                    throw new \DomainException('Já existe um recibo anterior sem classificação fiscal Payments completa ou divergente; emissão de recibo bloqueada.');
                }

                $linhasAnteriores[$lineNo] = true;
                $liquidosRestantes[$lineNo - 1] -= $valorLiquidoAnterior;
                $impostosRestantes[$lineNo - 1] -= $valorImpostoAnterior;
                $brutosRestantes[$lineNo - 1] -= $valorBrutoAnteriorLinha;
                $somaLiquidaAnterior += $valorLiquidoAnterior;
                $somaImpostoAnterior += $valorImpostoAnterior;
                $somaBrutaAnterior += $valorBrutoAnteriorLinha;
            }

            $brutoAnterior = Dinheiro::centimos($reciboAnterior->valor);

            if (
                count($linhasAnteriores) !== count($linhas)
                || $somaBrutaAnterior !== $brutoAnterior
                || $somaLiquidaAnterior + $somaImpostoAnterior !== $brutoAnterior
                || $somaImpostoAnterior !== Dinheiro::multiplicarDividirPorExcesso($brutoAnterior, $totalImposto, $totalBruto)
                || $brutoAnterior > $totalBruto - $brutoAcumulado
                || $somaImpostoAnterior > $totalImposto - $impostoAcumulado
            ) {
                throw new \DomainException('Um recibo anterior não coincide com os totais assinados ou excede o saldo bruto/IVA da factura.');
            }

            $brutoAcumulado += $brutoAnterior;
            $impostoAcumulado += $somaImpostoAnterior;
        }

        if ($valorBrutoCentimos > $totalBruto - $brutoAcumulado) {
            throw new \DomainException('O recibo excede o saldo bruto ainda disponível na factura. A alocação foi bloqueada.');
        }

        // O IVA do recibo tem de coincidir com o valor que a assinatura fiscal calcula
        // para este documento individual; nunca substituir o cálculo assinado por um
        // arredondamento acumulado entre recibos.
        $impostoRecebido = Dinheiro::multiplicarDividirPorExcesso($valorBrutoCentimos, $totalImposto, $totalBruto);

        if ($impostoRecebido > array_sum($impostosRestantes)) {
            throw new \DomainException('O recibo excede o saldo bruto ou o saldo de IVA ainda disponível na factura. A alocação foi bloqueada.');
        }

        $liquidoRecebido = $valorBrutoCentimos - $impostoRecebido;

        if ($liquidoRecebido > array_sum($liquidosRestantes)) {
            throw new \DomainException('O valor líquido do recibo excede o saldo fiscal restante das linhas da factura.');
        }

        // A base tributável e o IVA são distribuídos separadamente pelos saldos
        // remanescentes de cada linha; assim, taxas diferentes não são fundidas.
        $valoresLiquidosPorLinha = Dinheiro::distribuirProporcionalmente($liquidoRecebido, $liquidosRestantes);
        $valoresImpostoPorLinha = Dinheiro::distribuirProporcionalmente($impostoRecebido, $impostosRestantes);

        $alocacoes = [];
        $liquidoAlocado = 0;
        $impostoAlocado = 0;
        $brutoAlocado = 0;

        foreach ($linhas as $indice => $linha) {
            $liquido = $valoresLiquidosPorLinha[$indice] ?? null;
            $imposto = $valoresImpostoPorLinha[$indice] ?? null;

            if (
                ! is_int($liquido) || $liquido < 0
                || ! is_int($imposto) || $imposto < 0
                || $liquido > $liquidosRestantes[$indice]
                || $imposto > $impostosRestantes[$indice]
                || $liquido + $imposto > $brutosRestantes[$indice]
            ) {
                throw new \DomainException('A distribuição do recibo ultrapassa o saldo líquido, IVA ou bruto de uma linha; a emissão foi bloqueada.');
            }

            // Reutiliza a classificação fiscal central já usada no SAF-T de facturas;
            // não traduz códigos da API JSON para o domínio próprio de Payments.
            $classificacao = $classificacoesPorLinha[$indice];

            $bruto = $liquido + $imposto;
            $liquidoAlocado += $liquido;
            $impostoAlocado += $imposto;
            $brutoAlocado += $bruto;

            $alocacoes[] = [
                'lineNo' => $indice + 1,
                'sourceDocumentNo' => $numeroDocumento,
                'sourceDocumentDate' => $dataDocumento,
                'valor_sem_iva_centimos' => $liquido,
                'valor_iva_centimos' => $imposto,
                'valor_total_centimos' => $bruto,
                'tax_type' => $classificacao['tax_type'],
                'tax_code' => $classificacao['tax_code'],
                'tax_exemption_code' => $classificacao['tax_exemption_code'],
                'tax_exemption_reason' => $classificacao['tax_exemption_reason'],
                'tax_percentage' => $classificacao['tax_percentage'],
            ];
        }

        if (
            $liquidoAlocado !== $liquidoRecebido
            || $impostoAlocado !== $impostoRecebido
            || $brutoAlocado !== $valorBrutoCentimos
        ) {
            throw new \DomainException('A distribuição fiscal por linha não reconcilia com os valores assinados do recibo; a emissão foi bloqueada.');
        }

        return $alocacoes;
    }

    /**
     * Valor em dívida: total + notas de débito − recibos − notas de crédito − abatimentos.
     */
    public function saldoEmCentimos(Fatura $fatura): int
    {
        return $this->resumoDaFatura($fatura)['saldo'];
    }

    /** @return array{recebido: int, creditado: int, abatido: int, saldo: int} em cêntimos */
    public function resumoDaFatura(Fatura $fatura): array
    {
        GuardaEmissao::garantirTenant((int) $fatura->empresa_id);

        // Não confiar nos totais de uma instância recebida pelo chamador:
        // reler o documento canónico dentro da empresa proprietária.
        $fatura = Fatura::withoutGlobalScopes()
            ->where('empresa_id', $fatura->empresa_id)
            ->findOrFail($fatura->id);

        [$recebido, $creditado, $debitado, $abatido] = $this->recebidoECreditado((int) $fatura->empresa_id, (int) $fatura->id);

        $notas = NotaCreditoDebito::withoutGlobalScopes()
            ->where('empresa_id', $fatura->empresa_id)
            ->where('fatura_id', $fatura->id)
            ->where('estado', 'emitida')
            ->get(['tipo', 'valor_sem_iva']);

        $creditadoSemIva = $notas->where('tipo', 'credito')
            ->sum(fn ($nota) => Dinheiro::centimos($nota->valor_sem_iva));
        $debitadoSemIva = $notas->where('tipo', 'debito')
            ->sum(fn ($nota) => Dinheiro::centimos($nota->valor_sem_iva));

        return [
            'recebido' => $recebido,
            'creditado' => $creditado,
            'creditado_sem_iva' => (int) $creditadoSemIva,
            'debitado' => $debitado,
            'debitado_sem_iva' => (int) $debitadoSemIva,
            'abatido' => $abatido,
            'saldo' => Dinheiro::centimos($fatura->valor_total) + $debitado - $recebido - $creditado - $abatido,
        ];
    }

    /** @return array{0: int, 1: int, 2: int, 3: int} [recebido, creditado, debitado, abatido por adiantamentos] em cêntimos */
    protected function recebidoECreditado(int $empresaId, int $faturaId): array
    {
        $recebido = Recibo::withoutGlobalScopes()
            ->where('empresa_id', $empresaId)
            ->where('fatura_id', $faturaId)
            ->where('estado', 'emitido')
            ->get(['valor'])
            ->sum(fn ($recibo) => Dinheiro::centimos($recibo->valor));

        $creditado = NotaCreditoDebito::withoutGlobalScopes()
            ->where('empresa_id', $empresaId)
            ->where('fatura_id', $faturaId)
            ->where('tipo', 'credito')
            ->where('estado', 'emitida')
            ->get(['valor_total'])
            ->sum(fn ($nota) => Dinheiro::centimos($nota->valor_total));

        $debitado = NotaCreditoDebito::withoutGlobalScopes()
            ->where('empresa_id', $empresaId)
            ->where('fatura_id', $faturaId)
            ->where('tipo', 'debito')
            ->where('estado', 'emitida')
            ->get(['valor_total'])
            ->sum(fn ($nota) => Dinheiro::centimos($nota->valor_total));

        $abatido = (int) DB::table('adiantamento_abatimentos')
            ->where('empresa_id', $empresaId)
            ->where('fatura_final_id', $faturaId)
            ->sum('valor_centimos');

        return [(int) $recebido, (int) $creditado, (int) $debitado, $abatido];
    }
}
