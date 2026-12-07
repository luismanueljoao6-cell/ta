<?php

namespace Modules\Faturacao\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Core\Models\Empresa;
use Modules\Faturacao\Exceptions\AssinaturaFiscalException;
use Modules\Faturacao\Models\Fatura;
use Modules\Faturacao\Models\FaturaLinha;
use Modules\Faturacao\Models\NotaCreditoDebito;
use Modules\Faturacao\Models\NotaCreditoDebitoLinha;
use Modules\Faturacao\Models\Recibo;
use Modules\Faturacao\Support\ConfiguracaoFiscalEmpresa;
use Modules\Faturacao\Support\Dinheiro;
use Modules\Faturacao\Support\SafTPaymentMechanism;
use RuntimeException;
use Modules\Faturacao\Support\Jws;
use RuntimeException;

/**
 * Regras que se podem verificar SEM o XSD oficial: coerência interna dos documentos
 * emitidos no período. Passar aqui não significa "conforme ao SAF-T (AO)" — isso só
 * o XSD oficial (SafTValidadorXsd) e a AGT podem dizer. Falhar aqui significa que o
 * ficheiro nunca devia ser publicado, qualquer que seja o XSD.
 *
 * Todas as queries filtram explicitamente por empresa_id e ignoram a TenantScope
 * (mesma regra do SafTExportService), por isso funcionam em jobs e comandos.
 */
class SafTPreValidacao
{
    public const MAX_ERROS = 100;

    protected SafTExportService $exportador;

    public function __construct(SafTExportService $exportador)
    {
        $this->exportador = $exportador;
    }

    /** @return list<string> problemas encontrados; vazio quando nada impede a geração */
    public function validar(Empresa $empresa, Carbon $inicio, Carbon $fim): array
    {
        $erros = [...$this->validarConfiguracao(), ...$this->validarCabecalho($empresa)];

        if (trim((string) $empresa->nif) === '') {
            $erros[] = 'A empresa não tem NIF: o cabeçalho do SAF-T (AO) fica inválido.';
        }

        $de = $inicio->toDateString();
        $ate = $fim->toDateString();

        foreach ([Fatura::class, NotaCreditoDebito::class] as $modelo) {
            // serie_id => [número sequencial, hash, referência] do documento anterior
            $anterior = [];

            $documentos = $modelo::withoutGlobalScopes()
                ->where('empresa_id', $empresa->id)
                ->where('estado', 'emitida')
                ->where('data_emissao', '>=', $de)
                ->where('data_emissao', '<', Carbon::parse($ate)->addDay()->toDateString())
                ->with('linhas')
                ->orderBy('serie_id')
                ->orderBy('numero_sequencial')
                ->lazy(200);

            foreach ($documentos as $documento) {
                foreach ($this->verificarContinuidade($documento, $anterior) as $erro) {
                    $erros[] = $erro;
                }

                foreach ($this->verificarDocumento($documento) as $erro) {
                    $erros[] = $erro;
                }

                $erroAssinatura = $this->verificarAssinatura($documento);

                if ($erroAssinatura !== null) {
                    $erros[] = $erroAssinatura;
                }

                if (count($erros) >= self::MAX_ERROS) {
                    break 2;
                }
            }
        }

        foreach ($this->validarRecibos($empresa, $de, $ate) as $erro) {
            $erros[] = $erro;
        }

        foreach ($this->validarAbatimentos($empresa, $de, $ate) as $erro) {
            $erros[] = $erro;
        }

        // A geração só pode usar dados históricos comprovadamente congelados.
        // Snapshots ausentes/inconsistentes bloqueiam o período; nunca reconstruir pelo cadastro actual.
        $auditoriaSnapshots = app(AuditarSnapshotsFiscais::class)->auditar($empresa, $inicio, $fim);

        foreach ($auditoriaSnapshots['documentos'] as $documentoAuditado) {
            if ($documentoAuditado['estado'] === 'completo') {
                continue;
            }

            $detalhes = implode(' ', $documentoAuditado['problemas']);
            $erros[] = "{$documentoAuditado['referencia']}: snapshot fiscal {$documentoAuditado['estado']}; exportação bloqueada. {$detalhes}";
        }

        return array_slice(array_values(array_unique($erros)), 0, self::MAX_ERROS);
    }

    /**
     * Recibos emitidos no período: numeração, cadeia de hash, campos obrigatórios e
     * reconciliação das alocações fiscais acumuladas com as linhas da factura de origem.
     *
     * @return list<string>
     */
    public function validarRecibos(Empresa $empresa, string $de, string $ate): array
    {
        $erros = [];
        $anterior = [];
        $paymentRefs = [];
        $faturasVerificadas = [];
        $faturasAlocacoesVerificadas = [];

        $existeReciboNoPeriodo = Recibo::withoutGlobalScopes()
            ->where('empresa_id', $empresa->id)
            ->whereIn('estado', ['emitido', 'anulado'])
            ->where('data_emissao', '>=', $de)
            ->where('data_emissao', '<', Carbon::parse($ate)->addDay()->toDateString())
            ->exists();

        if ($existeReciboNoPeriodo) {
            $erros[] = 'O período contém recibos, mas o serializador SAF-T de Payments está bloqueado até fechar DocumentStatus, métodos, linhas de origem, impostos e totais.';
        }

        $recibos = Recibo::withoutGlobalScopes()
            ->where('empresa_id', $empresa->id)
            ->whereIn('estado', ['emitido', 'anulado'])
            ->where('data_emissao', '>=', $de)
            ->where('data_emissao', '<', Carbon::parse($ate)->addDay()->toDateString())
            ->orderBy('serie_id')
            ->orderBy('numero_sequencial')
            ->lazy(200);

        foreach ($recibos as $recibo) {
            foreach ($this->verificarContinuidade($recibo, $anterior) as $erro) {
                $erros[] = $erro;
            }

            $ref = $this->referencia($recibo);

            $numeroDocumentoOriginal = (string) $recibo->numero_documento;
            $paymentRefNo = trim($numeroDocumentoOriginal);
            $tipoPagamento = $recibo->tipoDocumentoFiscal();
            $numeroSequencial = (int) $recibo->numero_sequencial;

            if (
                $paymentRefNo === ''
                || $numeroDocumentoOriginal !== $paymentRefNo
                || mb_strlen($paymentRefNo) > 60
                || ! preg_match('/^([^ ]+) ([^\/\^ ]+)\/([0-9]+)$/', $paymentRefNo, $partesPaymentRef)
                || ! in_array($tipoPagamento, ['RC', 'RG', 'AR'], true)
                || ($partesPaymentRef[1] ?? null) !== $tipoPagamento
                || (int) ($partesPaymentRef[3] ?? 0) !== $numeroSequencial
                || $numeroSequencial < 1
            ) {
                $erros[] = "{$ref}: PaymentRefNo inválido; deve respeitar o tipo, o identificador/série e o número sequencial do XSD SAF-T AO 1.01_01.";
            } elseif (isset($paymentRefs[$paymentRefNo])) {
                $erros[] = "{$ref}: PaymentRefNo duplicado com {$paymentRefs[$paymentRefNo]}; o XSD SAF-T AO exige identificadores únicos em Payments.";
            } else {
                $paymentRefs[$paymentRefNo] = $ref;
            }

            if (trim((string) $recibo->hash) === '') {
                $erros[] = "{$ref}: recibo sem hash (assinatura); não pode entrar no SAF-T.";
            } else {
                $erroAssinatura = $this->verificarAssinatura($recibo);

                if ($erroAssinatura !== null) {
                    $erros[] = $erroAssinatura;
                }
            }

            if ($recibo->chave_versao === null) {
                $erros[] = "{$ref}: recibo sem versão da chave de assinatura.";
            }

            if ($recibo->data_hora_sistema === null) {
                $erros[] = "{$ref}: recibo sem data/hora de sistema (SystemEntryDate).";
            }

            if ($recibo->data_pagamento === null
                || ! is_array($recibo->snapshot_fiscal)
                || ($recibo->snapshot_fiscal['documento']['data_pagamento'] ?? null) !== $recibo->data_pagamento->format('Y-m-d')) {
                $erros[] = "{$ref}: data efectiva de pagamento ausente ou divergente do snapshot fiscal; PaymentDate não pode ser inferida.";
            }

            $snapshotRecibo = is_array($recibo->snapshot_fiscal) ? $recibo->snapshot_fiscal : [];
            $documentoRecibo = is_array($snapshotRecibo['documento'] ?? null) ? $snapshotRecibo['documento'] : [];
            $configuracaoRecibo = is_array($snapshotRecibo['configuracao_fiscal'] ?? null) ? $snapshotRecibo['configuracao_fiscal'] : [];
            $sourcePayment = $configuracaoRecibo['source_payment'] ?? null;
            $sourceIdOriginal = $configuracaoRecibo['source_id'] ?? null;
            $sourceIdPagamento = is_string($sourceIdOriginal) ? trim($sourceIdOriginal) : '';

            if ($sourcePayment !== 'P') {
                $erros[] = "{$ref}: SourcePayment do recibo ausente ou incompatível com documento produzido pelo sistema (P).";
            }

            if ($sourceIdPagamento === '' || mb_strlen($sourceIdPagamento) > 30) {
                $erros[] = "{$ref}: SourceID do recibo ausente ou excede 30 caracteres no snapshot fiscal.";
            }

            $meioPagamentoOriginal = $documentoRecibo['meio_pagamento'] ?? null;
            $meioPagamento = is_string($meioPagamentoOriginal) ? $meioPagamentoOriginal : '';
            $mecanismoPersistido = $documentoRecibo['saft_payment_mechanism'] ?? null;
            $mecanismoActual = $recibo->saft_payment_mechanism;
            if ($mecanismoPersistido !== $mecanismoActual) {
                $erros[] = "{$ref}: mecanismo de pagamento SAF-T diverge do snapshot fiscal.";
            } elseif ($meioPagamento === 'multicaixa') {
                if (! SafTPaymentMechanism::permitidoParaMulticaixa(is_string($mecanismoPersistido) ? $mecanismoPersistido : null)) {
                    $erros[] = "{$ref}: pagamento Multicaixa sem mecanismo SAF-T específico (MB, CD ou CC); não será inferido.";
                }
            } else {
                $mapeamentoMeios = is_array($configuracaoRecibo['saft_meios_pagamento'] ?? null)
                    ? $configuracaoRecibo['saft_meios_pagamento']
                    : [];
                $mecanismoEsperado = $mapeamentoMeios[$meioPagamento] ?? null;

                if (! is_string($mecanismoEsperado)
                    || ! SafTPaymentMechanism::permitido($mecanismoEsperado)
                    || $mecanismoPersistido !== $mecanismoEsperado) {
                    $erros[] = "{$ref}: meio de pagamento sem mapeamento SAF-T válido e congelado no snapshot.";
                }
            }

            try {
                if (Dinheiro::centimos($recibo->valor) <= 0) {
                    $erros[] = "{$ref}: o valor do recibo tem de ser superior a zero.";
                }
            } catch (InvalidArgumentException $e) {
                $erros[] = "{$ref}: {$e->getMessage()}";
            }

            if (
                $recibo->fatura_id !== null
                && $recibo->tipoDocumentoFiscal() === 'RG'
                && ! isset($faturasAlocacoesVerificadas[$recibo->fatura_id])
            ) {
                $faturasAlocacoesVerificadas[$recibo->fatura_id] = true;

                foreach ($this->validarAlocacoesFatura((int) $empresa->id, (int) $recibo->fatura_id, $ref) as $erro) {
                    $erros[] = $erro;
                }
            }

            if ($recibo->fatura_id && ! isset($faturasVerificadas[$recibo->fatura_id])) {
                $faturasVerificadas[$recibo->fatura_id] = true;

                $fatura = Fatura::withoutGlobalScopes()
                    ->where('empresa_id', $empresa->id)
                    ->find($recibo->fatura_id);

                if (! $fatura) {
                    $erros[] = "{$ref}: a fatura de origem não existe nesta empresa.";
                } else {
                    if ((int) $fatura->cliente_id !== (int) $recibo->cliente_id) {
                        $erros[] = "{$ref}: o cliente do recibo difere do cliente da fatura {$fatura->numero_documento}.";
                    }

                    $recebido = (int) Recibo::withoutGlobalScopes()
                        ->where('empresa_id', $empresa->id)
                        ->where('fatura_id', $fatura->id)
                        ->where('estado', 'emitido')
                        ->get(['valor'])
                        ->sum(fn ($r) => Dinheiro::centimos($r->valor));

                    if ($recebido > Dinheiro::centimos($fatura->valor_total)) {
                        $erros[] = "Recibos da fatura {$fatura->numero_documento}: o total recebido (".Dinheiro::formatar($recebido).') excede o total da fatura ('.Dinheiro::formatar(Dinheiro::centimos($fatura->valor_total)).').';
                    }
                }
            }

            if (count($erros) >= self::MAX_ERROS) {
                break;
            }
        }

        return $erros;
    }

    /**
     * Confirma que a repartição congelada de um recibo coincide com as linhas,
     * os valores e a classificação fiscal da factura de origem.
     *
     * @return list<string>
     */
    protected function validarAlocacoesFatura(int $empresaId, int $faturaId, string $referencia): array
    {
        $erros = [];
        $fatura = Fatura::withoutGlobalScopes()
            ->where('empresa_id', $empresaId)
            ->with('linhas')
            ->find($faturaId);

        if (! $fatura || ! $fatura->estaEmitido()) {
            return ["{$referencia}: factura de origem ausente ou não emitida para validar as alocações."];
        }

        $linhas = $fatura->linhas->values();
        $snapshotFatura = is_array($fatura->snapshot_fiscal) ? $fatura->snapshot_fiscal : [];
        $configuracaoFiscalOrigem = is_array($snapshotFatura['configuracao_fiscal'] ?? null)
            ? $snapshotFatura['configuracao_fiscal']
            : [];
        $linhasSnapshotOrigem = collect((array) ($snapshotFatura['linhas'] ?? []))->keyBy('linha_id');

        if ($linhas->isEmpty()) {
            return ["{$referencia}: factura de origem sem linhas para validar as alocações."];
        }

        $liquidosRestantes = $linhas->map(fn ($linha): int => Dinheiro::centimos($linha->valor_sem_iva))->all();
        $impostosRestantes = $linhas->map(fn ($linha): int => Dinheiro::centimos($linha->valor_iva))->all();
        $brutosRestantes = $linhas->map(fn ($linha): int => Dinheiro::centimos($linha->valor_total))->all();
        $numeroOrigem = (string) $fatura->numero_documento;
        $dataOrigem = $fatura->data_emissao?->format('Y-m-d');

        $recibos = Recibo::withoutGlobalScopes()
            ->where('empresa_id', $empresaId)
            ->where('fatura_id', $faturaId)
            ->where('estado', 'emitido')
            ->orderBy('numero_sequencial')
            ->get(['id', 'numero_documento', 'valor', 'alocacoes_fiscais']);

        foreach ($recibos as $recibo) {
            $alocacoes = $recibo->alocacoes_fiscais;

            if (! is_array($alocacoes) || count($alocacoes) !== $linhas->count()) {
                $erros[] = "{$referencia}: recibo {$recibo->numero_documento} sem alocações fiscais completas por linha.";

                continue;
            }

            $vistos = [];
            $liquidoTotal = 0;
            $impostoTotal = 0;
            $brutoTotal = 0;

            foreach ($alocacoes as $alocacao) {
                if (! is_array($alocacao)) {
                    $erros[] = "{$referencia}: recibo {$recibo->numero_documento} contém alocação fiscal com estrutura inválida.";

                    continue;
                }

                $lineNo = filter_var($alocacao['lineNo'] ?? null, FILTER_VALIDATE_INT);
                $liquido = $alocacao['valor_sem_iva_centimos'] ?? null;
                $imposto = $alocacao['valor_iva_centimos'] ?? null;
                $bruto = $alocacao['valor_total_centimos'] ?? null;

                if (
                    $lineNo === false || $lineNo < 1 || $lineNo > $linhas->count()
                    || isset($vistos[$lineNo])
                    || ($alocacao['sourceDocumentNo'] ?? null) !== $numeroOrigem
                    || ($alocacao['sourceDocumentDate'] ?? null) !== $dataOrigem
                    || ! is_int($liquido) || $liquido < 0
                    || ! is_int($imposto) || $imposto < 0
                    || ! is_int($bruto) || $bruto !== $liquido + $imposto
                ) {
                    $erros[] = "{$referencia}: recibo {$recibo->numero_documento} contém alocação incompleta, duplicada ou incoerente com a factura.";
                    continue;
                }

                $indice = $lineNo - 1;
                $linhaOrigem = $linhas[$indice];
                $classificacao = null;

                try {
                    if ($configuracaoFiscalOrigem === []) {
                        throw new \RuntimeException('Configuração fiscal histórica ausente.');
                    }

                    $classificacao = app(SafTExportService::class)->classificarImposto(
                        $fatura,
                        $linhaOrigem,
                        $configuracaoFiscalOrigem,
                    );
                } catch (\Throwable $excecao) {
                    $erros[] = "{$referencia}: não foi possível reconstruir a classificação fiscal da linha {$lineNo} da factura de origem: ".$excecao->getMessage();
                }

                $linhaSnapshotOrigem = $linhasSnapshotOrigem->get($linhaOrigem->id);
                $motivoSnapshotOrigem = is_array($linhaSnapshotOrigem['motivo_isencao'] ?? null)
                    ? $linhaSnapshotOrigem['motivo_isencao']
                    : [];
                $mencaoIsencaoEsperada = is_array($classificacao) && $classificacao[2] !== null
                    ? trim((string) ($motivoSnapshotOrigem['mencao'] ?? ''))
                    : null;

                if (
                    ! is_array($classificacao)
                    || ($alocacao['tax_type'] ?? null) !== $classificacao[0]
                    || ($alocacao['tax_code'] ?? null) !== $classificacao[1]
                    || ($alocacao['tax_exemption_code'] ?? null) !== $classificacao[2]
                    || ($alocacao['tax_exemption_reason'] ?? null) !== $mencaoIsencaoEsperada
                    || (string) ($alocacao['tax_percentage'] ?? '') !== (string) $linhaOrigem->taxa_iva
                    || ($classificacao[2] !== null && (mb_strlen($mencaoIsencaoEsperada) < 6 || mb_strlen($mencaoIsencaoEsperada) > 60))
                ) {
                    $erros[] = "{$referencia}: a classificação fiscal congelada na linha {$lineNo} do recibo {$recibo->numero_documento} está ausente ou diverge da factura.";
                    continue;
                }

                if (
                    $liquido > $liquidosRestantes[$indice]
                    || $imposto > $impostosRestantes[$indice]
                    || $bruto > $brutosRestantes[$indice]
                ) {
                    $erros[] = "{$referencia}: recibo {$recibo->numero_documento} excede o saldo fiscal da linha {$lineNo} da factura.";
                    continue;
                }

                $vistos[$lineNo] = true;
                $liquidosRestantes[$indice] -= $liquido;
                $impostosRestantes[$indice] -= $imposto;
                $brutosRestantes[$indice] -= $bruto;
                $liquidoTotal += $liquido;
                $impostoTotal += $imposto;
                $brutoTotal += $bruto;
            }

            $impostoEsperado = Dinheiro::multiplicarDividirPorExcesso(
                $brutoTotal,
                Dinheiro::centimos($fatura->valor_iva),
                Dinheiro::centimos($fatura->valor_total),
            );

            if (
                count($vistos) !== $linhas->count()
                || $brutoTotal !== Dinheiro::centimos($recibo->valor)
                || $liquidoTotal + $impostoTotal !== $brutoTotal
                || $impostoTotal !== $impostoEsperado
            ) {
                $erros[] = "{$referencia}: base, IVA e bruto das alocações do recibo {$recibo->numero_documento} não reconciliam com o valor assinado.";
            }
        }

        return $erros;
    }

    /**
     * Abatimentos de adiantamentos (FA -> FT) registados no período.
     *
     * São contabilidade interna: não geram documento fiscal nem entram no SAF-T. Por isso (1) reconcilia-se
     * o registo interno com os documentos — mesma empresa, tipos FA/FT, mesmo cliente, totais — e (2) em
     * produção o SAF-T recusa períodos com abatimentos até a representação fiscal estar confirmada.
     *
     * @return list<string>
     */
    public function validarAbatimentos(Empresa $empresa, string $de, string $ate): array
    {
        $erros = [];

        $abatimentos = DB::table('adiantamento_abatimentos')
            ->where('empresa_id', $empresa->id)
            ->whereBetween('created_at', [$de.' 00:00:00', $ate.' 23:59:59'])
            ->orderBy('id')
            ->get();

        if ($abatimentos->isEmpty()) {
            return [];
        }

        $faturas = [];
        $buscar = function (int $id) use ($empresa, &$faturas): ?Fatura {
            return $faturas[$id] ??= Fatura::withoutGlobalScopes()->where('empresa_id', $empresa->id)->find($id);
        };

        $faVerificados = [];
        $ftVerificadas = [];

        foreach ($abatimentos as $abatimento) {
            $ref = "Abatimento #{$abatimento->id}";
            $fa = $buscar((int) $abatimento->fatura_adiantamento_id);
            $ft = $buscar((int) $abatimento->fatura_final_id);

            if (! $fa) {
                $erros[] = "{$ref}: o adiantamento #{$abatimento->fatura_adiantamento_id} não existe nesta empresa.";
            }

            if (! $ft) {
                $erros[] = "{$ref}: a fatura final #{$abatimento->fatura_final_id} não existe nesta empresa.";
            }

            if (! $fa || ! $ft) {
                continue;
            }

            if ($fa->tipoDocumentoFiscal() !== 'FA') {
                $erros[] = "{$ref}: o documento {$fa->numero_documento} não é uma fatura de adiantamento (FA).";
            }

            if ($ft->tipoDocumentoFiscal() !== 'FT') {
                $erros[] = "{$ref}: o documento {$ft->numero_documento} não é uma fatura (FT).";
            }

            if ((int) $fa->cliente_id !== (int) $ft->cliente_id) {
                $erros[] = "{$ref}: o adiantamento {$fa->numero_documento} e a fatura final {$ft->numero_documento} são de clientes diferentes.";
            }

            if (! isset($faVerificados[$fa->id])) {
                $faVerificados[$fa->id] = true;

                $abatido = (int) DB::table('adiantamento_abatimentos')
                    ->where('empresa_id', $empresa->id)
                    ->where('fatura_adiantamento_id', $fa->id)
                    ->sum('valor_centimos');

                $resumo = app(ReciboService::class)->resumoDaFatura($fa);
                $liquido = (int) $resumo['recebido'] - (int) $resumo['creditado'];

                if ($abatido > $liquido) {
                    $erros[] = "Adiantamento {$fa->numero_documento}: o total abatido (".Dinheiro::formatar($abatido).') excede o recebido líquido de notas de crédito ('.Dinheiro::formatar($liquido).').';
                }
            }

            if (! isset($ftVerificadas[$ft->id])) {
                $ftVerificadas[$ft->id] = true;

                $abatido = (int) DB::table('adiantamento_abatimentos')
                    ->where('empresa_id', $empresa->id)
                    ->where('fatura_final_id', $ft->id)
                    ->sum('valor_centimos');

                if ($abatido > Dinheiro::centimos($ft->valor_total)) {
                    $erros[] = "Fatura final {$ft->numero_documento}: o total abatido (".Dinheiro::formatar($abatido).') excede o total da fatura ('.Dinheiro::formatar(Dinheiro::centimos($ft->valor_total)).').';
                }
            }
        }

        if (app()->isProduction() && ! config('faturacao.abatimentos_adiantamento_confirmados')) {
            $erros[] = "O período tem {$abatimentos->count()} abatimento(s) de adiantamentos (FA -> FT), que hoje são só contabilidade interna: "
                .'a representação fiscal (AGT/SAF-T) ainda não está confirmada (FATURACAO_ABATIMENTOS_ADIANTAMENTO_CONFIRMADOS; ver docs/homologacao-agt.md, ponto H3).';
        }

        return $erros;
    }

    /**
     * Configuração coerente: toda a taxa aceite na emissão tem de ter código SAF-T,
     * senão a emissão passa e a exportação rebenta a meio.
     *
     * @return list<string>
     */
    public function validarConfiguracao(): array
    {
        $erros = [];
        $codigos = (array) config('faturacao.agt.codigos_taxa', []);
        $descricoes = (array) config('faturacao.agt.descricoes_taxa', []);

        foreach ((array) config('faturacao.taxas_iva_permitidas', []) as $taxa) {
            if ((float) $taxa <= 0) {
                continue;
            }

            $chave = number_format((float) $taxa, 2, '.', '');
            $codigo = $codigos[$chave] ?? null;

            if (! is_string($codigo) || trim($codigo) === '') {
                $erros[] = "A taxa de IVA {$chave}% é aceite na emissão mas não tem código SAF-T (AO) em faturacao.agt.codigos_taxa.";
            }
            if (is_string($codigo) && ! preg_match('/^(?:NOR|ISE|OUT|[0-9.]+|NS|NA)$/', $codigo)) {
                $erros[] = "O código {$codigo} da taxa {$chave}% não é permitido pelo XSD SAF-T AO 1.01_01.";
            }
            if (is_string($codigo) && trim((string) ($descricoes[$codigo] ?? '')) === '') {
                $erros[] = "O código {$codigo} da taxa {$chave}% não tem Description para TaxTableEntry.";
            }
        }

        return $erros;
    }

    /**
     * Valida antes da geração os identificadores que não podem ser inferidos
     * nem substituídos por valores fictícios no cabeçalho SAF-T.
     *
     * @return list<string>
     */
    public function validarCabecalho(Empresa $empresa): array
    {
        $erros = [];
        $fiscal = ConfiguracaoFiscalEmpresa::obter((int) $empresa->id);
        $nif = trim((string) $empresa->nif);
        $registo = trim((string) $empresa->numero_registo_comercial);
        $morada = trim((string) $empresa->morada);
        $municipio = trim((string) $empresa->municipio);
        $productId = trim((string) config('faturacao.saft_product_id', ''));
        $productCompanyTaxId = trim((string) config('faturacao.saft_product_company_tax_id', ''));
        $validationNumber = trim((string) config('faturacao.saft_software_validation_number', ''));
        $sourceId = trim((string) config('faturacao.saft_source_id', ''));

        if (! preg_match('/^[0-9]{10,15}$/', $nif)) {
            $erros[] = 'O NIF da empresa tem de ter 10 a 15 algarismos, sem espaços nem prefixo.';
        }
        if ($registo === '' || mb_strlen($registo) > 50) {
            $erros[] = 'Falta o número de registo comercial (CompanyID) ou excede 50 caracteres.';
        }
        if ($morada === '' || mb_strlen($morada) > 200 || $municipio === '' || mb_strlen($municipio) > 50) {
            $erros[] = 'A morada e o município da empresa são obrigatórios e têm limites definidos pelo XSD.';
        }
        if (trim((string) ($fiscal['saft_tax_entity'] ?? '')) === '' || mb_strlen((string) $fiscal['saft_tax_entity']) > 20) {
            $erros[] = 'Falta o código TaxEntity da empresa ou excede 20 caracteres.';
        }
        if ($productCompanyTaxId === '' || mb_strlen($productCompanyTaxId) > 20) {
            $erros[] = 'Falta ProductCompanyTaxID do produtor do software ou excede 20 caracteres.';
        }
        if (! preg_match('~^[^/]{1,}\/[^/]{1,}$~', $productId) || mb_strlen($productId) > 255) {
            $erros[] = 'FATURACAO_SAFT_PRODUCT_ID tem de seguir Nome da aplicação/Nome da empresa produtora (máximo 255 caracteres).';
        }
        if (! preg_match('/^(?:[0-9]+\/AGT\/[0-9]{4}|0)$/', $validationNumber)) {
            $erros[] = 'FATURACAO_SAFT_SOFTWARE_VALIDATION_NUMBER tem de seguir NNN/AGT/AAAA ou 0.';
        }
        if ($sourceId === '' || mb_strlen($sourceId) > 30) {
            $erros[] = 'Falta SourceID ou excede 30 caracteres.';
        }
        if (mb_strlen((string) config('faturacao.agt.software.product_version', '1.0.0')) > 30) {
            $erros[] = 'ProductVersion excede 30 caracteres.';
        }

        return $erros;
    }

    /**
     * Numeração sem lacunas e cadeia de hash contínua dentro de cada série.
     * Os documentos têm de chegar ordenados por série e número.
     *
     * @param  array<int, array{0: int, 1: string, 2: string}>  $anterior
     * @return list<string>
     */
    public function verificarContinuidade(Fatura|NotaCreditoDebito|Recibo $documento, array &$anterior): array
    {
        $erros = [];
        $serie = (int) $documento->serie_id;
        $numero = (int) $documento->numero_sequencial;
        $referencia = $this->referencia($documento);

        if (isset($anterior[$serie])) {
            [$numeroAnterior, $hashAnterior, $referenciaAnterior] = $anterior[$serie];

            if ($numero === $numeroAnterior) {
                $erros[] = "Número sequencial repetido na série #{$serie}: {$referencia} e {$referenciaAnterior}.";
            } elseif ($numero !== $numeroAnterior + 1) {
                $de = $numeroAnterior + 1;
                $ate = $numero - 1;
                $erros[] = "Lacuna na numeração da série #{$serie}: faltam os números {$de} a {$ate} entre {$referenciaAnterior} e {$referencia}.";
            } elseif ((string) $documento->hash_anterior !== $hashAnterior) {
                $erros[] = "Cadeia de hash interrompida na série #{$serie}: o hash anterior de {$referencia} não é o hash de {$referenciaAnterior}.";
            }
        }

        $anterior[$serie] = [$numero, (string) $documento->hash, $referencia];

        return $erros;
    }

    /**
     * A presença do JWS não prova a sua integridade. O SAF-T só pode incluir
     * documentos cuja assinatura seja verificável com a chave arquivada para
     * a empresa e versão exactas do documento.
     */
    protected function verificarAssinatura(Fatura|NotaCreditoDebito|Recibo $documento): ?string
    {
        $referencia = $this->referencia($documento);
        $jws = trim((string) $documento->hash);

        if ($jws === '') {
            return null;
        }

        $versao = (int) $documento->chave_versao;
        $assinaturas = app(AssinaturaFiscalService::class);
        $chavePublica = $assinaturas->chavePublicaDaVersao((int) $documento->empresa_id, $versao);

        if (! is_string($chavePublica) || $chavePublica === '') {
            return "{$referencia}: não existe chave pública arquivada para a versão {$versao}; a assinatura não pode ser validada para o SAF-T.";
        }

        try {
            $payload = Jws::payload($jws);

            if (! is_string($payload)) {
                return "{$referencia}: o JWS está mal formado e não pode ser validado para o SAF-T.";
            }

            if (! $assinaturas->verificarComPem($payload, $jws, $chavePublica)) {
                return "{$referencia}: a assinatura criptográfica JWS é inválida ou o payload foi adulterado.";
            }

            // A assinatura tem de corresponder aos dados fiscais actualmente
            // persistidos; validar apenas a assinatura não detecta alterações
            // directas na BD posteriores à emissão.
            $payloadEsperado = $documento->construirStringParaAssinar();

            if (! hash_equals($payloadEsperado, $payload)) {
                return "{$referencia}: os dados fiscais persistidos divergem do payload originalmente assinado.";
            }
        } catch (AssinaturaFiscalException|InvalidArgumentException $e) {
            return "{$referencia}: falha ao verificar a assinatura JWS: ".$e->getMessage();
        }

        return null;
    }

    /**
     * Campos obrigatórios, totais do documento vs soma das linhas, e cada linha.
     *
     * @return list<string>
     */
    public function verificarDocumento(Fatura|NotaCreditoDebito $documento): array
    {
        $erros = [];
        $referencia = $this->referencia($documento);

        if (trim((string) $documento->numero_documento) === '') {
            $erros[] = "{$referencia}: sem número de documento.";
        }
        if ($documento instanceof Fatura && $documento->tipoDocumentoFiscal() === 'FA') {
            $erros[] = "{$referencia}: FA não pertence ao enum InvoiceType do XSD 1.01_01; não pode ser exportada como factura.";
        }
        if ($documento instanceof NotaCreditoDebito && $documento->tipo === 'debito') {
            $codigoNaoSujeicao = strtoupper(trim((string) config('faturacao.agt.nd_codigo_nao_sujeicao', '')));
            $mencaoNaoSujeicao = trim((string) config('faturacao.agt.nd_mencao_nao_sujeicao', ''));
            if (! preg_match('/^(M[0-9]{2})+$/', $codigoNaoSujeicao)
                || mb_strlen($mencaoNaoSujeicao) < 6 || mb_strlen($mencaoNaoSujeicao) > 60) {
                $erros[] = "{$referencia}: falta código Mxx e menção de não sujeição válidos para SAF-T.";
            }
        }

        if (trim((string) $documento->hash) === '') {
            $erros[] = "{$referencia}: sem hash (assinatura); não pode entrar no SAF-T.";
        }

        if ($documento->chave_versao === null) {
            $erros[] = "{$referencia}: sem versão da chave de assinatura.";
        }

        if ($documento->data_hora_sistema === null) {
            $erros[] = "{$referencia}: sem data/hora de sistema (SystemEntryDate).";
        }

        $linhas = $documento->linhas;

        if ($linhas->isEmpty()) {
            $erros[] = "{$referencia}: documento emitido sem linhas.";

            return $erros;
        }

        try {
            $campos = ['valor_sem_iva' => 'valor sem IVA', 'valor_iva' => 'IVA', 'valor_total' => 'total'];

            foreach ($campos as $campo => $rotulo) {
                $doc = Dinheiro::centimos($documento->{$campo});
                $soma = (int) $linhas->sum(fn ($l) => Dinheiro::centimos($l->{$campo}));

                if ($doc !== $soma) {
                    $erros[] = "{$referencia}: {$rotulo} do documento (".Dinheiro::formatar($doc).') difere da soma das linhas ('.Dinheiro::formatar($soma).').';
                }
            }

            if (Dinheiro::centimos($documento->valor_sem_iva) + Dinheiro::centimos($documento->valor_iva) !== Dinheiro::centimos($documento->valor_total)) {
                $erros[] = "{$referencia}: valor sem IVA + IVA não é igual ao total.";
            }
        } catch (InvalidArgumentException $e) {
            $erros[] = "{$referencia}: {$e->getMessage()}";
        }

        foreach ($linhas->values() as $indice => $linha) {
            foreach ($this->verificarLinha($documento, $linha, $referencia, $indice + 1) as $erro) {
                $erros[] = $erro;
            }
        }

        return $erros;
    }

    /** @return list<string> */
    protected function verificarLinha(Fatura|NotaCreditoDebito $documento, object $linha, string $referencia, int $numero): array
    {
        $erros = [];

        // Mesma classificação que o exportador usa: se ela rebenta, o SAF-T nunca seria gerado.
        try {
            [, , $motivo] = $this->exportador->classificarImposto($documento, $linha);

            if ($motivo !== null && app()->isProduction() && ! config('faturacao.motivos_isencao_confirmados')) {
                $erros[] = "{$referencia} (linha {$numero}): usa o código {$motivo}, mas a tabela de motivos de isenção ainda não foi confirmada contra o anexo oficial (FATURACAO_MOTIVOS_ISENCAO_CONFIRMADOS).";
            }
        } catch (RuntimeException $e) {
            $erros[] = "{$referencia} (linha {$numero}): {$e->getMessage()}";
        }

        if ($linha->produto_id === null) {
            $erros[] = "{$referencia} (linha {$numero}): sem produto de catálogo associado; ProductCode obrigatório no SAF-T.";
        }
        if ($linha->tax_point_date === null) {
            $erros[] = "{$referencia} (linha {$numero}): TaxPointDate em falta.";
        }

        // Os valores gravados têm de bater com o recálculo (quantidade × preço; IVA por excesso).
        if ($linha instanceof FaturaLinha || $linha instanceof NotaCreditoDebitoLinha) {
            try {
                $v = Dinheiro::calcularLinha($linha->quantidade, $linha->preco_unitario, $linha->taxa_iva);

                if (Dinheiro::centimos($v['sem_iva']) !== Dinheiro::centimos($linha->valor_sem_iva)
                    || Dinheiro::centimos($v['iva']) !== Dinheiro::centimos($linha->valor_iva)
                    || Dinheiro::centimos($v['total']) !== Dinheiro::centimos($linha->valor_total)) {
                    $erros[] = "{$referencia} (linha {$numero}): os valores gravados não correspondem ao recálculo (quantidade × preço, IVA arredondado por excesso).";
                }
            } catch (InvalidArgumentException $e) {
                $erros[] = "{$referencia} (linha {$numero}): {$e->getMessage()}";
            }
        }

        return $erros;
    }

    protected function referencia(Fatura|NotaCreditoDebito|Recibo $documento): string
    {
        $numero = trim((string) $documento->numero_documento);

        return $numero !== '' ? $numero : 'documento #'.$documento->getKey();
    }
}
