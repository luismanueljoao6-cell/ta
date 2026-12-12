<?php

namespace Modules\Faturacao\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Faturacao\Models\Cliente;
use Modules\Faturacao\Models\Fatura;
use Modules\Faturacao\Models\NotaCreditoDebito;
use Modules\Faturacao\Models\NotaCreditoDebitoLinha;
use Modules\Faturacao\Support\Dinheiro;
use Modules\Faturacao\Support\GuardaEmissao;
use Modules\Faturacao\Support\SnapshotFiscalDocumento;
use Modules\Faturacao\Support\ValidacaoLinhas;
use Throwable;

/**
 * Uma Fatura emitida é imutável: a ÚNICA forma de a corrigir é uma Nota de
 * Crédito (total ou parcial). Cadeia de hash própria (série NC/ND).
 */
class NotaCreditoDebitoService
{
    public function __construct(
        protected NumeracaoService $numeracaoService,
        protected AssinaturaFiscalService $assinaturaFiscalService,
    ) {}

    /**
     * Anulação TOTAL (uma única vez por fatura). Para correções parciais usa
     * criarRascunho() com as linhas a corrigir.
     */
    public function criarParaAnularFatura(Fatura $fatura, string $motivo): NotaCreditoDebito
    {
        GuardaEmissao::garantirTenant((int) $fatura->empresa_id);

        // Lock na fatura: dois pedidos de anulação em simultâneo ficam
        // serializados e o segundo já vê o rascunho do primeiro.
        return DB::transaction(function () use ($fatura, $motivo) {
            $origem = Fatura::withoutGlobalScopes()
                ->where('empresa_id', $fatura->empresa_id)
                ->lockForUpdate()
                ->findOrFail($fatura->id);

            return $this->prepararAnulacaoTotal($origem, $motivo);
        });
    }

    protected function prepararAnulacaoTotal(Fatura $fatura, string $motivo): NotaCreditoDebito
    {
        if (! $fatura->estaEmitido()) {
            throw new \InvalidArgumentException('Só é possível emitir uma nota de crédito sobre uma fatura já emitida.');
        }

        $jaTemCredito = NotaCreditoDebito::withoutGlobalScopes()
            ->where('empresa_id', $fatura->empresa_id)
            ->where('fatura_id', $fatura->id)
            ->where('tipo', 'credito')
            ->exists();

        if ($jaTemCredito) {
            throw new \DomainException('Esta fatura já tem uma nota de crédito associada.');
        }

        $this->garantirAdiantamentoSemAbatimentos($fatura);

        $linhas = $fatura->linhas()->get()->map(fn ($linha) => [
            'fatura_linha_id' => $linha->id,
            'tipo_ajuste' => 'quantidade',
            'descricao' => $linha->descricao,
            'quantidade' => $linha->quantidade,
            'preco_unitario' => $linha->preco_unitario,
            'preco_unitario_base' => $linha->preco_unitario_base ?? $linha->preco_unitario,
            'taxa_iva' => $linha->taxa_iva,
            'operation_type' => $linha->operation_type,
            'motivo_isencao' => $linha->motivo_isencao,
        ])->all();

        return $this->criarRascunho($fatura->empresa_id, $fatura->cliente_id, 'credito', $motivo, $linhas, $fatura->id, 'anulacao');
    }

    /**
     * @param  array<int, array{descricao: string, quantidade: float, preco_unitario: float, preco_unitario_base?: float, taxa_iva: float, operation_type?: string|null}>  $linhas
     */
    /** Elimina uma nota ainda em rascunho; uma nota emitida é um documento fiscal e não se apaga. */
    public function eliminarRascunho(NotaCreditoDebito $nota): void
    {
        GuardaEmissao::garantirTenant((int) $nota->empresa_id);

        DB::transaction(function () use ($nota) {
            $atual = NotaCreditoDebito::withoutGlobalScopes()
                ->where('empresa_id', $nota->empresa_id)
                ->lockForUpdate()
                ->findOrFail($nota->id);

            if ($atual->estado !== 'rascunho') {
                throw new \DomainException('Só é possível apagar notas em rascunho.');
            }

            $atual->linhas()->delete();
            $atual->delete();
        });

        Log::info('Rascunho de nota eliminado', [
            'nota_id' => $nota->id,
            'empresa_id' => $nota->empresa_id,
        ]);
    }

    public function criarRascunho(
        int $empresaId,
        int $clienteId,
        string $tipo,
        string $motivo,
        array $linhas,
        ?int $faturaId = null,
        string $tipoCorrecao = 'rectificacao',
    ): NotaCreditoDebito {
        GuardaEmissao::garantirTenant($empresaId);

        if (! in_array($tipo, ['credito', 'debito'], true)) {
            throw new \InvalidArgumentException("Tipo inválido: usa 'credito' ou 'debito'.");
        }

        if (trim($motivo) === '') {
            throw new \InvalidArgumentException('O motivo é obrigatório.');
        }

        if ($tipo === 'credito' && $faturaId === null) {
            throw new \DomainException('Uma nota de crédito exige a fatura de origem.');
        }

        if (empty($linhas)) {
            throw new \InvalidArgumentException('Uma nota de crédito/débito precisa de pelo menos uma linha.');
        }

        $cliente = Cliente::withoutGlobalScopes()->where('empresa_id', $empresaId)->find($clienteId);

        if (! $cliente) {
            throw new \DomainException('O cliente não pertence a esta empresa.');
        }

        $debitoSemIva = $this->debitoSemIva($tipo);

        if ($debitoSemIva) {
            foreach (array_values($linhas) as $indice => $dadosLinha) {
                if (! array_key_exists('taxa_iva', $dadosLinha)) {
                    throw new \InvalidArgumentException('A taxa de IVA é obrigatória para esta nota de débito.');
                }
                if (Dinheiro::centimos($dadosLinha['taxa_iva']) !== 0) {
                    throw new \DomainException('Linha '.($indice + 1).': uma nota de débito não liquida IVA; a taxa tem de ser 0.');
                }
            }
        }

        if ($faturaId !== null) {
            $origem = Fatura::withoutGlobalScopes()->where('empresa_id', $empresaId)->find($faturaId);

            if (! $origem || ! $origem->estaEmitido()) {
                throw new \DomainException('A fatura de origem tem de existir nesta empresa e estar emitida.');
            }

            if ((int) $origem->cliente_id !== $clienteId) {
                throw new \DomainException('O cliente da nota tem de ser o da fatura de origem.');
            }

            if ($tipo === 'credito') {
                if (! in_array($tipoCorrecao, ['anulacao', 'rectificacao'], true)) {
                    throw new \InvalidArgumentException('A intenção fiscal da nota de crédito é inválida.');
                }

                $linhas = $this->reconstruirLinhasCreditoDaOrigem($origem, $linhas);

                if ($tipoCorrecao === 'anulacao') {
                    $originais = $origem->linhas()->get()->keyBy('id');
                    if (count($linhas) !== $originais->count()) {
                        throw new \DomainException('A anulação total tem de incluir todas as linhas da factura original.');
                    }
                    foreach ($linhas as $linha) {
                        $original = $originais->get((int) $linha['fatura_linha_id']);
                        if (! $original
                            || $linha['tipo_ajuste'] !== 'quantidade'
                            || (float) $linha['quantidade'] !== (float) $original->quantidade
                            || Dinheiro::centimos($linha['preco_unitario']) !== Dinheiro::centimos($original->preco_unitario)) {
                            throw new \DomainException('A anulação total tem de reverter integralmente todas as linhas originais.');
                        }
                    }
                }
            }
        }

        // Notas de crédito espelham a fatura original: não se re-verificam as taxas (mas as linhas isentas
        // têm de trazer o motivo de isenção). Notas de débito sem IVA não usam a tabela de taxas nem levam
        // motivo de isenção: exigem taxa 0 (abaixo).
        ValidacaoLinhas::validar(
            $linhas,
            $empresaId,
            verificarTaxas: $tipo === 'debito' && ! $debitoSemIva,
            exigirMotivoIsencao: $tipo === 'credito' || ($tipo === 'debito' && ! $debitoSemIva),
            // Uma NC herda o fundamento histórico da fatura; não pode ser bloqueada
            // porque a empresa desativou entretanto esse motivo nos novos documentos.
            verificarMotivoAtivo: $tipo !== 'credito',
            verificarMotivoConfirmado: $tipo !== 'credito',
        );

        return DB::transaction(function () use ($empresaId, $clienteId, $tipo, $motivo, $linhas, $faturaId, $debitoSemIva, $tipoCorrecao) {
            $tipoDocumento = $tipo === 'debito' ? 'ND' : 'NC';

            $nota = NotaCreditoDebito::create([
                'empresa_id' => $empresaId,
                'cliente_id' => $clienteId,
                'fatura_id' => $faturaId,
                'tipo' => $tipo,
                'tipo_correcao' => $tipo === 'credito' ? $tipoCorrecao : null,
                'motivo' => $motivo,
                'serie_id' => $this->numeracaoService->obterOuCriarSerie($empresaId, $tipoDocumento)->id,
                'estado' => 'rascunho',
                'moeda' => 'AOA',
            ]);

            foreach (array_values($linhas) as $indice => $dadosLinha) {
                (new NotaCreditoDebitoLinha([
                    'nota_credito_debito_id' => $nota->id,
                    'produto_id' => $dadosLinha['produto_id'] ?? null,
                    'fatura_linha_id' => $dadosLinha['fatura_linha_id'] ?? null,
                    'tipo_ajuste' => $dadosLinha['tipo_ajuste'] ?? null,
                    'descricao' => $dadosLinha['descricao'],
                    'quantidade' => $dadosLinha['quantidade'],
                    'preco_unitario' => $dadosLinha['preco_unitario'],
                    'preco_unitario_base' => $dadosLinha['preco_unitario_base'] ?? $dadosLinha['preco_unitario'],
                    'taxa_iva' => $dadosLinha['taxa_iva'],
                    'operation_type' => isset($dadosLinha['operation_type']) ? strtoupper(trim((string) $dadosLinha['operation_type'])) : null,
                    'motivo_isencao' => $debitoSemIva ? null : ValidacaoLinhas::normalizarMotivo($dadosLinha['motivo_isencao'] ?? null),
                    'ordem' => $indice,
                    'tax_point_date' => $dadosLinha['tax_point_date'] ?? null,
                ]))->calcularValores()->save();
            }

            $this->recalcularTotais($nota);

            return $nota->fresh('linhas');
        });
    }

    /**
     * Reconstrói os campos fiscais da NC a partir das linhas imutáveis da factura.
     *
     * @param  array<int, array<string, mixed>>  $linhas
     * @return array<int, array<string, mixed>>
     */
    protected function reconstruirLinhasCreditoDaOrigem(Fatura $origem, array $linhas): array
    {
        $ids = array_map(fn (array $linha) => (int) ($linha['fatura_linha_id'] ?? 0), $linhas);

        if (in_array(0, $ids, true) || count($ids) !== count(array_unique($ids))) {
            throw new \DomainException('Cada linha da nota de crédito tem de identificar uma linha original única, sem repetições.');
        }

        $originais = $origem->linhas()->whereIn('id', $ids)->get()->keyBy('id');

        if ($originais->count() !== count($ids)) {
            throw new \DomainException('Uma ou mais linhas não pertencem à factura de origem.');
        }

        return array_values(array_map(function (array $dados) use ($originais): array {
            $original = $originais->get((int) $dados['fatura_linha_id']);
            $tipoAjuste = $dados['tipo_ajuste'] ?? 'quantidade';

            if (! in_array($tipoAjuste, ['quantidade', 'valor'], true)) {
                throw new \DomainException('Tipo de ajuste inválido na linha da nota de crédito.');
            }

            if ($tipoAjuste === 'quantidade') {
                $quantidade = $dados['quantidade'] ?? null;
                if (! is_numeric($quantidade) || (float) $quantidade <= 0) {
                    throw new \DomainException('A quantidade creditada tem de ser positiva e não pode exceder a quantidade original.');
                }
                $preco = $original->preco_unitario;
            } else {
                $valor = $dados['valor_ajuste'] ?? null;
                if (! is_numeric($valor) || Dinheiro::centimos($valor) <= 0) {
                    throw new \DomainException('O valor do ajuste tem de ser positivo.');
                }
                $quantidade = '1';
                $preco = $valor;
            }

            return [
                'fatura_linha_id' => $original->id,
                'produto_id' => $original->produto_id,
                'tipo_ajuste' => $tipoAjuste,
                'descricao' => $original->descricao,
                'quantidade' => $quantidade,
                'preco_unitario' => $preco,
                'preco_unitario_base' => $tipoAjuste === 'valor' ? $preco : ($original->preco_unitario_base ?? $original->preco_unitario),
                'taxa_iva' => $original->taxa_iva,
                'operation_type' => $original->operation_type,
                'tax_point_date' => $original->tax_point_date?->format('Y-m-d'),
                'motivo_isencao' => $original->motivo_isencao,
            ];
        }, $linhas));
    }

    /**
     * Idempotente e seguro sob concorrência: relê a nota com lock dentro da
     * transação (antes verificava um objeto em memória → números duplicados).
     */
    public function emitir(NotaCreditoDebito $nota): NotaCreditoDebito
    {
        GuardaEmissao::garantirTenant((int) $nota->empresa_id);

        try {
            return DB::transaction(function () use ($nota) {
                $nota = NotaCreditoDebito::withoutGlobalScopes()
                    ->where('empresa_id', $nota->empresa_id)
                    ->lockForUpdate()
                    ->findOrFail($nota->id);

                if ($nota->estaEmitido()) {
                    return $nota->fresh('linhas');
                }

                GuardaEmissao::garantir((int) $nota->empresa_id);

                if ($nota->linhas()->doesntExist()) {
                    throw new \DomainException('Não é possível emitir uma nota sem linhas.');
                }

                $this->reconstruirRascunhoCreditoAntesDaEmissao($nota);

                // Uma ND pode estar associada a uma factura. Revalidar essa ligação
                // no momento irreversível da emissão, não confiar apenas no rascunho.
                if ($nota->tipo === 'debito' && $nota->fatura_id !== null) {
                    $origem = Fatura::withoutGlobalScopes()
                        ->where('empresa_id', $nota->empresa_id)
                        ->lockForUpdate()
                        ->find($nota->fatura_id);

                    if (! $origem
                        || ! $origem->estaEmitido()
                        || (int) $origem->cliente_id !== (int) $nota->cliente_id) {
                        throw new \\DomainException('A factura de origem da nota de débito deixou de ser válida para esta empresa e cliente.');
                    }
                }
                // NC herda a data original; ND tem de a declarar no próprio rascunho.
                ValidacaoLinhas::validarDatasFactoTributario(
                    $nota->linhas()->orderBy('ordem')->get(),
                    $nota->tipoDocumentoFiscal(),
                );
                $this->recalcularTotais($nota);
                $this->garantirDebitoSemIva($nota);
                $this->garantirLimiteDeCredito($nota);

                $resultado = $this->numeracaoService->proximoNumero($nota->empresa_id, $nota->tipoDocumentoFiscal());

                $hashAnterior = $this->numeracaoService->hashDoDocumentoAnterior(
                    NotaCreditoDebito::class,
                    $resultado['serie']->id,
                    $resultado['numero_sequencial'],
                );

                $nota->serie_id = $resultado['serie']->id;
                // Preserva também o snapshot da fatura original quando a nota a corrige.
                $nota->snapshot_fiscal = SnapshotFiscalDocumento::capturar($nota);

                $this->assinaturaFiscalService->assinarEEmitir(
                    $nota,
                    $resultado['numero_sequencial'],
                    $resultado['numero_documento'],
                    now(),
                    $hashAnterior,
                );

                $nota->save();

                Log::info('Nota de crédito/débito emitida', [
                    'nota_id' => $nota->id,
                    'numero_documento' => $nota->numero_documento,
                    'fatura_id' => $nota->fatura_id,
                ]);

                return $nota->fresh('linhas');
            }, attempts: 5);
        } catch (Throwable $e) {
            Log::error('Falha ao emitir nota de crédito/débito', [
                'nota_id' => $nota->id,
                'erro_tipo' => $e::class,
            ]);

            throw $e;
        }
    }

    /**
     * Revalida e reconstrói os dados fiscais na emissão, pois um rascunho ainda é mutável.
     * A associação e os valores não podem ser confiados apenas porque passaram na criação.
     */
    protected function reconstruirRascunhoCreditoAntesDaEmissao(NotaCreditoDebito $nota): void
    {
        if ($nota->tipo !== 'credito') {
            return;
        }

        if (! $nota->fatura_id) {
            throw new \DomainException('Uma nota de crédito exige a factura original.');
        }

        $origem = Fatura::withoutGlobalScopes()
            ->where('empresa_id', $nota->empresa_id)
            ->lockForUpdate()
            ->findOrFail($nota->fatura_id);

        if (! $origem->estaEmitido() || (int) $origem->cliente_id !== (int) $nota->cliente_id) {
            throw new \DomainException('A factura original da nota de crédito deixou de ser válida.');
        }

        $linhasExistentes = $nota->linhas()->get();
        if ($linhasExistentes->isEmpty() || $linhasExistentes->contains(fn ($linha) => ! $linha->fatura_linha_id)) {
            throw new \DomainException('Este rascunho antigo não tem associação segura às linhas originais. Cria uma nova nota de crédito.');
        }

        $dados = $linhasExistentes->map(fn ($linha) => [
            'fatura_linha_id' => $linha->fatura_linha_id,
            'tipo_ajuste' => $linha->tipo_ajuste,
            'quantidade' => $linha->quantidade,
            'valor_ajuste' => $linha->tipo_ajuste === 'valor' ? $linha->preco_unitario : null,
        ])->all();

        $reconstruidas = $this->reconstruirLinhasCreditoDaOrigem($origem, $dados);
        if ($nota->tipo_correcao === 'anulacao') {
            $originais = $origem->linhas()->get()->keyBy('id');
            if (count($reconstruidas) !== $originais->count()) {
                throw new \DomainException('A anulação total tem de incluir todas as linhas da factura original.');
            }
            foreach ($reconstruidas as $linha) {
                $original = $originais->get((int) $linha['fatura_linha_id']);
                if (! $original
                    || $linha['tipo_ajuste'] !== 'quantidade'
                    || (float) $linha['quantidade'] !== (float) $original->quantidade) {
                    throw new \DomainException('A anulação total tem de reverter integralmente todas as linhas originais.');
                }
            }
        }

        foreach ($linhasExistentes as $indice => $linha) {
            $dadosOriginais = $reconstruidas[$indice];
            $linha->fill([
                'descricao' => $dadosOriginais['descricao'],
                'quantidade' => $dadosOriginais['quantidade'],
                'preco_unitario' => $dadosOriginais['preco_unitario'],
                'preco_unitario_base' => $dadosOriginais['preco_unitario_base'],
                'taxa_iva' => $dadosOriginais['taxa_iva'],
                'operation_type' => $dadosOriginais['operation_type'],
                'motivo_isencao' => $dadosOriginais['motivo_isencao'],
                'fatura_linha_id' => $dadosOriginais['fatura_linha_id'],
                'tipo_ajuste' => $dadosOriginais['tipo_ajuste'],
            ]);
            $linha->calcularValores()->save();
        }
    }

    /** Soma das NC emitidas + esta nota nunca pode exceder o valor da fatura. */
    protected function garantirLimiteDeCredito(NotaCreditoDebito $nota): void
    {
        if ($nota->tipo !== 'credito') {
            return;
        }

        if (! $nota->fatura_id) {
            throw new \DomainException('Uma nota de crédito exige a fatura de origem.');
        }

        // Lock na fatura serializa emissões concorrentes de NC sobre ela.
        $fatura = Fatura::withoutGlobalScopes()
            ->where('empresa_id', $nota->empresa_id)
            ->lockForUpdate()
            ->findOrFail($nota->fatura_id);

        $anteriores = NotaCreditoDebito::withoutGlobalScopes()
            ->where('empresa_id', $nota->empresa_id)
            ->where('fatura_id', $fatura->id)
            ->where('tipo', 'credito')
            ->where('estado', 'emitida')
            ->where('id', '!=', $nota->id)
            ->get(['id', 'valor_total']);

        $jaCreditado = $anteriores->sum(fn ($n) => Dinheiro::centimos($n->valor_total));

        // O IVA de cada linha arredonda-se por excesso: creditar a mesma linha em várias notas pode
        // somar até 1 cêntimo por linha acima do IVA original. Essa folga é só arredondamento; o valor
        // líquido (garantirLimitePorTaxa) continua estritamente limitado ao faturado.
        $linhasCreditadas = (int) DB::table('notas_credito_debito_linhas')
            ->whereIn('nota_credito_debito_id', $anteriores->pluck('id')->push($nota->id)->all())
            ->count();

        if ($jaCreditado + Dinheiro::centimos($nota->valor_total) > Dinheiro::centimos($fatura->valor_total) + $linhasCreditadas) {
            throw new \DomainException('O total creditado excede o valor da fatura de origem.');
        }

        $this->garantirCreditoCompativelComAbatimentos($nota, $fatura, (int) $jaCreditado);
        $this->garantirLimitePorTaxa($nota, $fatura);
        $this->garantirLimitePorLinha($nota, $fatura);
    }

    /**
     * Impede que as notas excedam a quantidade ou a base líquida de cada linha original.
     * Notas legadas sem associação impedem novos créditos: não se adivinha o consumo histórico.
     */
    protected function garantirLimitePorLinha(NotaCreditoDebito $nota, Fatura $fatura): void
    {
        $idsAnteriores = NotaCreditoDebito::withoutGlobalScopes()
            ->where('empresa_id', $nota->empresa_id)
            ->where('fatura_id', $fatura->id)
            ->where('tipo', 'credito')
            ->where('estado', 'emitida')
            ->where('id', '!=', $nota->id)
            ->pluck('id');

        if ($idsAnteriores->isNotEmpty()
            && DB::table('notas_credito_debito_linhas')
                ->whereIn('nota_credito_debito_id', $idsAnteriores)
                ->whereNull('fatura_linha_id')
                ->exists()) {
            throw new \DomainException('Esta factura tem notas de crédito antigas sem associação segura às linhas. É necessária reconciliação antes de emitir novos créditos.');
        }

        // O Query Builder não aplica os casts decimais do Eloquent. SQLite pode
        // devolver DECIMAL como float; força texto na fronteira SQL para manter
        // a aritmética monetária exacta e compatível com Dinheiro.
        $anteriores = DB::table('notas_credito_debito_linhas')
            ->selectRaw('fatura_linha_id, tipo_ajuste, quantidade, CAST(valor_sem_iva AS CHAR) AS valor_sem_iva')
            ->whereIn('nota_credito_debito_id', $idsAnteriores)
            ->whereNotNull('fatura_linha_id')
            ->get()
            ->groupBy('fatura_linha_id');

        foreach ($nota->linhas()->get() as $linha) {
            if (! $linha->fatura_linha_id) {
                throw new \DomainException('A linha da nota de crédito não está associada à factura original.');
            }

            $original = $fatura->linhas()->whereKey($linha->fatura_linha_id)->first();
            if (! $original) {
                throw new \DomainException('A linha da nota de crédito não pertence à factura original.');
            }

            $anterioresLinha = $anteriores->get($linha->fatura_linha_id, collect());
            $valorAnterior = (int) $anterioresLinha->sum(fn ($item) => Dinheiro::centimos($item->valor_sem_iva));
            $valorAtual = Dinheiro::centimos($linha->valor_sem_iva);
            if ($valorAnterior + $valorAtual > Dinheiro::centimos($original->valor_sem_iva)) {
                throw new \DomainException('O valor creditado excede a base disponível da linha original.');
            }

            if ($linha->tipo_ajuste === 'quantidade') {
                $quantidadeAnterior = (float) $anterioresLinha
                    ->where('tipo_ajuste', 'quantidade')
                    ->sum('quantidade');
                if ($quantidadeAnterior + (float) $linha->quantidade > (float) $original->quantidade + 0.0005) {
                    throw new \DomainException('A quantidade creditada acumulada excede a quantidade da linha original.');
                }
            }
        }
    }

    /**
     * Além do total bruto, o valor líquido creditado a cada taxa de IVA nunca
     * pode exceder o valor líquido faturado a essa taxa (impede "trocar" IVA
     * entre taxas dentro do mesmo limite global).
     */
    protected function garantirLimitePorTaxa(NotaCreditoDebito $nota, Fatura $fatura): void
    {
        $agrupar = function ($linhas): array {
            $porTaxa = [];

            foreach ($linhas as $linha) {
                $taxa = number_format((float) $linha->taxa_iva, 2, '.', '');
                $porTaxa[$taxa] = ($porTaxa[$taxa] ?? 0) + Dinheiro::centimos($linha->valor_sem_iva);
            }

            return $porTaxa;
        };

        $faturado = $agrupar($fatura->linhas()->get());
        $creditado = $agrupar($nota->linhas()->get());

        $anteriores = NotaCreditoDebito::withoutGlobalScopes()
            ->where('empresa_id', $nota->empresa_id)
            ->where('fatura_id', $fatura->id)
            ->where('tipo', 'credito')
            ->where('estado', 'emitida')
            ->where('id', '!=', $nota->id)
            ->with('linhas')
            ->get();

        foreach ($anteriores as $anterior) {
            foreach ($agrupar($anterior->linhas) as $taxa => $valor) {
                $creditado[$taxa] = ($creditado[$taxa] ?? 0) + $valor;
            }
        }

        foreach ($creditado as $taxa => $valor) {
            if ($valor > ($faturado[$taxa] ?? 0)) {
                throw new \DomainException("O valor creditado à taxa de IVA {$taxa}% excede o valor faturado a essa taxa.");
            }
        }
    }

    /** Total já abatido de um adiantamento (FA) em faturas finais, em cêntimos. */
    protected function abatidoDoAdiantamento(int $empresaId, int $faturaId): int
    {
        return (int) DB::table('adiantamento_abatimentos')
            ->where('empresa_id', $empresaId)
            ->where('fatura_adiantamento_id', $faturaId)
            ->sum('valor_centimos');
    }

    /** Anulação total de um FA que já foi (em parte) abatido não é possível: o valor já foi usado. */
    protected function garantirAdiantamentoSemAbatimentos(Fatura $fatura): void
    {
        if ($fatura->tipoDocumentoFiscal() !== 'FA') {
            return;
        }

        if ($this->abatidoDoAdiantamento((int) $fatura->empresa_id, (int) $fatura->id) > 0) {
            throw new \DomainException('Este adiantamento já tem valores abatidos em faturas finais: a anulação total não é possível. Emita uma nota de crédito parcial sobre a parte não abatida.');
        }
    }

    /** Num FA, créditos + abatimentos nunca podem exceder o total do adiantamento. */
    protected function garantirCreditoCompativelComAbatimentos(NotaCreditoDebito $nota, Fatura $fatura, int $jaCreditado): void
    {
        if ($fatura->tipoDocumentoFiscal() !== 'FA') {
            return;
        }

        $abatido = $this->abatidoDoAdiantamento((int) $nota->empresa_id, (int) $fatura->id);

        if ($abatido > 0
            && $jaCreditado + Dinheiro::centimos($nota->valor_total) + $abatido > Dinheiro::centimos($fatura->valor_total)) {
            throw new \DomainException('Este adiantamento já tem valores abatidos em faturas finais: o crédito não pode incidir sobre a parte já abatida.');
        }
    }

    /** Uma nota de débito não liquida IVA, salvo se a configuração o permitir expressamente. */
    protected function debitoSemIva(string $tipo): bool
    {
        return $tipo === 'debito' && ! config('faturacao.nota_debito_liquida_iva', false);
    }

    /** Última barreira antes de emitir: rascunhos antigos com IVA não passam. */
    protected function garantirDebitoSemIva(NotaCreditoDebito $nota): void
    {
        if (! $this->debitoSemIva((string) $nota->tipo)) {
            return;
        }

        $comIva = Dinheiro::centimos($nota->valor_iva) !== 0
            || $nota->linhas()->get()->contains(fn ($linha) => Dinheiro::centimos($linha->taxa_iva) !== 0);

        if ($comIva) {
            throw new \DomainException('Uma nota de débito não pode liquidar IVA.');
        }
    }

    protected function recalcularTotais(NotaCreditoDebito $nota): void
    {
        $linhas = $nota->linhas()->get();

        $soma = fn (string $campo): string => Dinheiro::formatar(
            (int) $linhas->sum(fn ($l) => Dinheiro::centimos($l->{$campo}))
        );

        $nota->update([
            'valor_sem_iva' => $soma('valor_sem_iva'),
            'valor_iva' => $soma('valor_iva'),
            'valor_total' => $soma('valor_total'),
        ]);
    }
}
