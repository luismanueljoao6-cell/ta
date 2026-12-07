<?php

namespace Modules\Faturacao\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Core\Models\Empresa;
use Modules\Faturacao\Models\Cliente;
use Modules\Faturacao\Models\Fatura;
use Modules\Faturacao\Models\FaturaLinha;
use Modules\Faturacao\Models\Produto;
use Modules\Faturacao\Support\Dinheiro;
use Modules\Faturacao\Support\GuardaEmissao;
use Modules\Faturacao\Support\SnapshotFiscalDocumento;
use Modules\Faturacao\Support\ValidacaoLinhas;
use Throwable;

class FaturaService
{
    public function __construct(
        protected NumeracaoService $numeracaoService,
        protected AssinaturaFiscalService $assinaturaFiscalService,
        protected StockService $stockService,
    ) {}

    /**
     * @param  array<int, array{produto_id?: int, descricao: string, quantidade: int|string, preco_unitario: int|string, preco_unitario_base?: int|string, taxa_iva: int|string, motivo_isencao?: string|null, operation_type?: string|null, tax_point_date?: string|null}>  $linhas
     */
    public function criarRascunho(Empresa $empresa, Cliente $cliente, array $linhas, ?string $observacoes = null): Fatura
    {
        return $this->criarRascunhoTipo('FT', $empresa, $cliente, $linhas, $observacoes);
    }

    /**
     * Rascunho de FATURA DE ADIANTAMENTO (FA). Emite-se com emitir(), como qualquer fatura,
     * mas numera numa série FA própria e segue para a AGT com documentType FA.
     *
     * @param  array<int, array<string, mixed>>  $linhas  mesmo formato de criarRascunho()
     */
    public function criarRascunhoAdiantamento(Empresa $empresa, Cliente $cliente, array $linhas, ?string $observacoes = null): Fatura
    {
        return $this->criarRascunhoTipo('FA', $empresa, $cliente, $linhas, $observacoes);
    }

    /**
     * @param  array<int, array<string, mixed>>  $linhas
     */
    protected function criarRascunhoTipo(string $tipo, Empresa $empresa, Cliente $cliente, array $linhas, ?string $observacoes = null): Fatura
    {
        GuardaEmissao::garantirTenant((int) $empresa->id);

        if (empty($linhas)) {
            throw new \InvalidArgumentException('Uma fatura precisa de pelo menos uma linha.');
        }

        if ((int) $cliente->empresa_id !== (int) $empresa->id) {
            throw new \DomainException('O cliente não pertence a esta empresa.');
        }

        ValidacaoLinhas::validar($linhas, (int) $empresa->id);

        return DB::transaction(function () use ($tipo, $empresa, $cliente, $linhas, $observacoes) {
            $fatura = Fatura::create([
                'empresa_id' => $empresa->id,
                'cliente_id' => $cliente->id,
                // Série do ano corrente, só como referência do tipo: a série
                // DEFINITIVA (e o número) são atribuídos em emitir().
                'serie_id' => $this->numeracaoService->obterOuCriarSerie($empresa->id, $tipo)->id,
                'tipo_documento' => $tipo,
                'estado' => 'rascunho',
                'moeda' => 'AOA',
                'observacoes' => $observacoes,
            ]);

            $this->substituirLinhas($fatura, $linhas);
            $this->recalcularTotais($fatura);

            return $fatura->fresh('linhas');
        });
    }

    /**
     * Atribui número sequencial, encadeia o hash, assina (RSA) e marca como
     * emitida. Idempotente: emitir duas vezes devolve a mesma fatura sem
     * consumir um segundo número.
     *
     * @throws Throwable
     */
    public function emitir(Fatura $fatura): Fatura
    {
        try {
            return DB::transaction(function () use ($fatura) {
                // Lock explícito por empresa, SEM depender do tenant ambiente
                // (jobs, comandos e testes não passam pelo middleware).
                $fatura = Fatura::withoutGlobalScopes()
                    ->where('empresa_id', $fatura->empresa_id)
                    ->lockForUpdate()
                    ->findOrFail($fatura->id);

                if ($fatura->estaEmitido()) {
                    return $fatura->fresh('linhas');
                }

                GuardaEmissao::garantir((int) $fatura->empresa_id);

                GuardaEmissao::garantirLimiteMensalFaturas((int) $fatura->empresa_id);

                if ($fatura->linhas()->doesntExist()) {
                    throw new \DomainException('Não é possível emitir uma fatura sem linhas.');
                }

                // O valor assinado tem de bater exactamente com as linhas.
                // TaxPointDate não pode ser inferida da data de emissão.
                ValidacaoLinhas::validarDatasFactoTributario(
                    $fatura->linhas()->orderBy('ordem')->get(),
                    $fatura->tipoDocumentoFiscal(),
                );
                $this->recalcularTotais($fatura);

                $resultado = $this->numeracaoService->proximoNumero($fatura->empresa_id, $fatura->tipoDocumentoFiscal());

                $hashAnterior = $this->numeracaoService->hashDoDocumentoAnterior(
                    Fatura::class,
                    $resultado['serie']->id,
                    $resultado['numero_sequencial'],
                );

                $fatura->serie_id = $resultado['serie']->id;
                // O snapshot é gravado na mesma transação e antes da emissão imutável.
                $fatura->snapshot_fiscal = SnapshotFiscalDocumento::capturar($fatura);

                $this->assinaturaFiscalService->assinarEEmitir(
                    $fatura,
                    $resultado['numero_sequencial'],
                    $resultado['numero_documento'],
                    now(),
                    $hashAnterior,
                );

                $fatura->save();

                // Uma FT representa a venda; FA é adiantamento e não baixa stock.
                // Os movimentos ficam na mesma transação da emissão e são idempotentes por linha.
                if ($fatura->tipo_documento === 'FT') {
                    $empresa = Empresa::withoutGlobalScopes()->findOrFail($fatura->empresa_id);

                    foreach ($fatura->linhas as $linha) {
                        if (! $linha->produto_id) {
                            continue;
                        }

                        $produto = Produto::withTrashed()
                            ->withoutGlobalScopes()
                            ->where('empresa_id', $fatura->empresa_id)
                            ->find($linha->produto_id);

                        if (! $produto || ! $produto->controla_stock) {
                            continue;
                        }

                        $this->stockService->saida(
                            $empresa,
                            $produto,
                            (string) $linha->quantidade,
                            'Venda '.$fatura->numero_documento,
                            null,
                            'fatura:'.$fatura->id.':linha:'.$linha->id,
                        );
                    }
                }

                Log::info('Fatura emitida', [
                    'fatura_id' => $fatura->id,
                    'numero_documento' => $fatura->numero_documento,
                    'empresa_id' => $fatura->empresa_id,
                ]);

                return $fatura->fresh('linhas');
            }, attempts: 5);
        } catch (Throwable $e) {
            Log::error('Falha ao emitir fatura', [
                'fatura_id' => $fatura->id,
                'erro_tipo' => $e::class,
            ]);

            throw $e;
        }
    }

    /**
     * @param  array<int, array{produto_id?: int, descricao: string, quantidade: int|string, preco_unitario: int|string, taxa_iva: int|string, motivo_isencao?: string|null}>  $linhas
     */
    protected function substituirLinhas(Fatura $fatura, array $linhas): void
    {
        $fatura->linhas()->delete();

        foreach (array_values($linhas) as $indice => $dadosLinha) {
            $linha = new FaturaLinha([
                'fatura_id' => $fatura->id,
                'produto_id' => $dadosLinha['produto_id'] ?? null,
                'descricao' => $dadosLinha['descricao'],
                'quantidade' => $dadosLinha['quantidade'],
                'preco_unitario' => $dadosLinha['preco_unitario'],
                'preco_unitario_base' => $dadosLinha['preco_unitario_base'] ?? $dadosLinha['preco_unitario'],
                'taxa_iva' => $dadosLinha['taxa_iva'],
                'operation_type' => strtoupper(trim((string) ($dadosLinha['operation_type'] ?? config('faturacao.agt.operation_type_padrao', 'SG')))),
                'motivo_isencao' => ValidacaoLinhas::normalizarMotivo($dadosLinha['motivo_isencao'] ?? null),
                'ordem' => $indice,
                'tax_point_date' => $dadosLinha['tax_point_date'] ?? null,
            ]);

            $linha->calcularValores()->save();
        }
    }

    /**
     * Edita um RASCUNHO (substitui cliente, linhas e observações). Lock na
     * linha da fatura: uma edição e uma emissão em simultâneo ficam
     * serializadas e a segunda vê o estado final. Uma fatura emitida nunca
     * se edita — corrige-se por Nota de Crédito.
     *
     * @param  array<int, array{produto_id?: int|null, descricao: string, quantidade: int|string, preco_unitario: int|string, preco_unitario_base?: int|string|null, taxa_iva: int|string, motivo_isencao?: string|null, operation_type?: string|null}>  $linhas
     */
    public function atualizarRascunho(Fatura $fatura, Cliente $cliente, array $linhas, ?string $observacoes = null): Fatura
    {
        if (empty($linhas)) {
            throw new \InvalidArgumentException('Uma fatura precisa de pelo menos uma linha.');
        }

        if ((int) $cliente->empresa_id !== (int) $fatura->empresa_id) {
            throw new \DomainException('O cliente não pertence a esta empresa.');
        }

        ValidacaoLinhas::validar($linhas, (int) $fatura->empresa_id);

        return DB::transaction(function () use ($fatura, $cliente, $linhas, $observacoes) {
            $atual = $this->rascunhoComLock($fatura);

            $atual->update(['cliente_id' => $cliente->id, 'observacoes' => $observacoes]);

            $this->substituirLinhas($atual, $linhas);
            $this->recalcularTotais($atual);

            return $atual->fresh('linhas');
        });
    }

    /** Elimina um RASCUNHO (sem número nem assinatura). Documentos emitidos nunca se apagam. */
    public function eliminarRascunho(Fatura $fatura): void
    {
        DB::transaction(function () use ($fatura) {
            $atual = $this->rascunhoComLock($fatura);

            $atual->linhas()->delete();
            $atual->delete();
        });

        Log::info('Rascunho de fatura eliminado', [
            'fatura_id' => $fatura->id,
            'empresa_id' => $fatura->empresa_id,
        ]);
    }

    /** Relê o rascunho com lock, sem depender do tenant ambiente, e recusa qualquer outro estado. */
    protected function rascunhoComLock(Fatura $fatura): Fatura
    {
        $atual = Fatura::withoutGlobalScopes()
            ->where('empresa_id', $fatura->empresa_id)
            ->lockForUpdate()
            ->findOrFail($fatura->id);

        if ($atual->estado !== 'rascunho') {
            throw new \DomainException('Só é possível alterar ou apagar faturas em rascunho.');
        }

        return $atual;
    }

    protected function recalcularTotais(Fatura $fatura): void
    {
        $linhas = $fatura->linhas()->get();

        $soma = fn (string $campo): string => Dinheiro::formatar(
            (int) $linhas->sum(fn ($l) => Dinheiro::centimos($l->{$campo}))
        );

        $fatura->update([
            'valor_sem_iva' => $soma('valor_sem_iva'),
            'valor_iva' => $soma('valor_iva'),
            'valor_total' => $soma('valor_total'),
        ]);
    }
}
