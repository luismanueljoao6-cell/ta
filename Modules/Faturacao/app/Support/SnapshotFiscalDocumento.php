<?php

namespace Modules\Faturacao\Support;

use Modules\Core\Models\Empresa;
use Modules\Faturacao\Models\Cliente;
use Modules\Faturacao\Models\Fatura;
use Modules\Faturacao\Models\NotaCreditoDebito;
use Modules\Faturacao\Models\Produto;
use Modules\Faturacao\Models\Recibo;

/**
 * Congela os dados fiscais operacionais usados no momento de emissão.
 * Não substitui o payload assinado nem determina o enquadramento legal.
 */
final class SnapshotFiscalDocumento
{
    /**
     * Captura os dados fiscais próprios do recibo no momento da emissão.
     * A referência e o snapshot da factura são apenas informativos: o recibo
     * mantém o seu valor, moeda e meio de pagamento como fonte autónoma.
     */
    public static function capturarRecibo(Recibo $recibo): array
    {
        $empresa = Empresa::withoutGlobalScopes()
            ->findOrFail($recibo->empresa_id);
        $cliente = Cliente::withTrashed()
            ->withoutGlobalScopes()
            ->where('empresa_id', $recibo->empresa_id)
            ->findOrFail($recibo->cliente_id);

        $fatura = null;
        if ($recibo->fatura_id !== null) {
            $fatura = Fatura::withoutGlobalScopes()
                ->where('empresa_id', $recibo->empresa_id)
                ->findOrFail($recibo->fatura_id);
        }

        $faturaSnapshot = is_array($fatura?->snapshot_fiscal) ? $fatura->snapshot_fiscal : null;
        $faturacao = ConfiguracaoFiscalEmpresa::obter((int) $empresa->id);
        $adquirenteSnapshot = $fatura
            ? (is_array($faturaSnapshot['adquirente'] ?? null) ? $faturaSnapshot['adquirente'] : [])
            : [
                'cliente_id' => (int) $cliente->id,
                'nome' => $cliente->nome,
                'nif' => $cliente->nif,
                'pais' => $cliente->pais,
                'morada' => $cliente->morada,
                'telefone' => $cliente->telefone,
                'email' => $cliente->email,
                'saft_account_id' => $cliente->saft_account_id,
                'morada_detalhe' => $cliente->morada_detalhe,
                'morada_cidade' => $cliente->morada_cidade,
                'morada_codigo_postal' => $cliente->morada_codigo_postal,
                'morada_provincia' => $cliente->morada_provincia,
                'saft_self_billing_indicator' => $cliente->saft_self_billing_indicator,
            ];

        $identificadoresOrigem = is_array($faturaSnapshot['identificadores_saft'] ?? null)
            ? $faturaSnapshot['identificadores_saft']
            : [];
        $customerIdOrigem = $identificadoresOrigem['customer_id'] ?? null;
        $customerId = $fatura
            ? (($identificadoresOrigem['algoritmo'] ?? null) === IdentificadorHistoricoSafT::VERSAO
                && preg_match('/^C[a-f0-9]{29}$/', (string) $customerIdOrigem)
                ? $customerIdOrigem
                : (isset($adquirenteSnapshot['cliente_id'])
                    ? IdentificadorHistoricoSafT::customerId((int) $empresa->id, $adquirenteSnapshot)
                    : null))
            : IdentificadorHistoricoSafT::customerId((int) $empresa->id, $adquirenteSnapshot);

        $identificadoresAdquirente = [
            'algoritmo' => IdentificadorHistoricoSafT::VERSAO,
            'customer_id' => $customerId,
        ];

        return [
            'versao' => 2,
            'identificadores_saft' => $identificadoresAdquirente,
            'capturado_em' => now()->toIso8601String(),
            'emitente' => [
                'empresa_id' => (int) $empresa->id,
                'nome_comercial' => $empresa->nome_comercial,
                'nome_legal' => $empresa->nome_legal,
                'nif' => $empresa->nif,
                'numero_registo_comercial' => $empresa->numero_registo_comercial,
                'tax_entity' => $faturacao['saft_tax_entity'],
                'regime_fiscal_empresa' => $empresa->regime_fiscal,
                'morada' => $empresa->morada,
                'municipio' => $empresa->municipio,
                'provincia' => $empresa->provincia,
            ],
            'adquirente' => $adquirenteSnapshot,
            'configuracao_fiscal' => [
                'regime_iva' => $faturacao['regime_iva'],
                'taxa_iva_padrao' => $faturacao['taxa_iva_padrao'],
                'motivos_isencao_ativos' => $faturacao['motivos_isencao_ativos'],
                'taxas_iva_permitidas' => array_values((array) config('faturacao.taxas_iva_permitidas', [])),
                'motivos_isencao_confirmados' => (bool) config('faturacao.motivos_isencao_confirmados', false),
                'codigos_taxa' => (array) config('faturacao.agt.codigos_taxa', []),
                'descricoes_taxa' => (array) config('faturacao.agt.descricoes_taxa', []),
                'motivos_isencao' => (array) config('faturacao.motivos_isencao', []),
                'nd_codigo_nao_sujeicao' => strtoupper(trim((string) config('faturacao.agt.nd_codigo_nao_sujeicao', ''))),
                'nd_mencao_nao_sujeicao' => trim((string) config('faturacao.agt.nd_mencao_nao_sujeicao', '')),
                'regimes_especiais' => [
                    'autofaturacao' => $faturacao['saft_autofaturacao'],
                    'iva_caixa' => $faturacao['saft_iva_caixa'],
                    'faturacao_terceiros' => $faturacao['saft_faturacao_terceiros'],
                    'retencao_iva_terceiros' => $faturacao['saft_retencao_iva_terceiros'],
                ],
                'source_id' => trim((string) config('faturacao.saft_source_id', '')) ?: null,
                'source_billing' => 'P',
                // Valores congelados para serialização futura de Payments.
                'source_payment' => 'P',
                'saft_meios_pagamento' => (array) config('faturacao.saft_meios_pagamento', []),
            ],
            'documento' => [
                'tipo' => $recibo->tipoDocumentoFiscal(),
                'numero' => $recibo->numero_documento,
                'numero_sequencial' => $recibo->numero_sequencial,
                'data_emissao' => $recibo->data_emissao?->format('Y-m-d'),
                // Data de pagamento persistida no instante de emissão; não inferir de data_emissao.
                'data_pagamento' => $recibo->data_pagamento?->format('Y-m-d'),
                'data_hora_sistema' => $recibo->data_hora_sistema?->toIso8601String(),
                'estado' => $recibo->estado,
                'valor' => (string) $recibo->valor,
                'moeda' => (string) $recibo->moeda,
                'meio_pagamento' => $recibo->meio_pagamento,
                'saft_payment_mechanism' => $recibo->saft_payment_mechanism,
                'alocacoes_fiscais' => is_array($recibo->alocacoes_fiscais) ? $recibo->alocacoes_fiscais : null,
            ],
            'documento_origem' => $fatura ? [
                'fatura_id' => (int) $fatura->id,
                'tipo' => $fatura->tipoDocumentoFiscal(),
                'numero' => $fatura->numero_documento,
                'data_emissao' => $fatura->data_emissao?->format('Y-m-d'),
                'snapshot_fiscal' => is_array($faturaSnapshot) ? $faturaSnapshot : null,
            ] : null,
        ];
    }

    public static function capturar(Fatura|NotaCreditoDebito $documento): array
    {
        $empresa = Empresa::withoutGlobalScopes()->findOrFail($documento->empresa_id);
        $cliente = Cliente::withTrashed()->withoutGlobalScopes()
            ->where('empresa_id', $documento->empresa_id)
            ->findOrFail($documento->cliente_id);
        $snapshotOrigem = null;
        if ($documento instanceof NotaCreditoDebito && $documento->fatura_id) {
            $faturaOriginal = Fatura::withoutGlobalScopes()
                ->where('empresa_id', $documento->empresa_id)
                ->find($documento->fatura_id);
            $snapshotOrigem = is_array($faturaOriginal?->snapshot_fiscal) ? $faturaOriginal->snapshot_fiscal : null;
        }
        $adquirenteSnapshot = $documento instanceof NotaCreditoDebito && $documento->tipo === 'credito'
            ? (is_array($snapshotOrigem['adquirente'] ?? null) ? $snapshotOrigem['adquirente'] : [])
            : [
                'cliente_id' => (int) $cliente->id,
                'nome' => $cliente->nome,
                'nif' => $cliente->nif,
                'pais' => $cliente->pais,
                'morada' => $cliente->morada,
                'telefone' => $cliente->telefone,
                'email' => $cliente->email,
                'saft_account_id' => $cliente->saft_account_id,
                'morada_detalhe' => $cliente->morada_detalhe,
                'morada_cidade' => $cliente->morada_cidade,
                'morada_codigo_postal' => $cliente->morada_codigo_postal,
                'morada_provincia' => $cliente->morada_provincia,
                'saft_self_billing_indicator' => $cliente->saft_self_billing_indicator,
            ];
        $faturacao = ConfiguracaoFiscalEmpresa::obter((int) $empresa->id);
        $linhas = $documento->linhas()->get();
        $catalogo = (array) config('faturacao.motivos_isencao', []);
        $linhasOrigemPorId = collect($snapshotOrigem['linhas'] ?? [])->keyBy('linha_id');

        $snapshotLinhas = $linhas->map(function ($linha) use ($documento, $catalogo, $linhasOrigemPorId): array {
            $linhaOriginal = $documento instanceof NotaCreditoDebito && $documento->tipo === 'credito'
                ? $linha->linhaFatura
                : $linha;
            $produtoId = $linhaOriginal?->produto_id;
            $produtoOrigemSnapshot = null;
            $codigo = strtoupper(trim((string) $linha->motivo_isencao));
            $motivo = $codigo !== '' ? ($catalogo[$codigo] ?? null) : null;

            if ($documento instanceof NotaCreditoDebito && $documento->tipo === 'credito') {
                $linhaOrigemSnapshot = $linhasOrigemPorId->get($linhaOriginal?->id);
                $produtoOrigemSnapshot = is_array($linhaOrigemSnapshot['produto'] ?? null)
                    ? $linhaOrigemSnapshot['produto']
                    : null;
                $produtoSnapshot = $produtoOrigemSnapshot ?? [
                    'id' => $produtoId,
                    'codigo' => null,
                    'descricao' => (string) ($linhaOriginal?->descricao ?? $linha->descricao),
                    'unidade' => null,
                ];
            } else {
                $produto = $produtoId
                    ? Produto::withTrashed()
                        ->withoutGlobalScopes()
                        ->where('empresa_id', $documento->empresa_id)
                        ->find($produtoId)
                    : null;
                $produtoSnapshot = [
                    'id' => $produto?->id,
                    'codigo' => $produto?->codigo,
                    'descricao' => $produto?->nome ?? (string) $linha->descricao,
                    'unidade' => $produto?->unidade,
                    'saft_product_type' => $produto?->saft_product_type,
                    'saft_product_number_code' => $produto?->saft_product_number_code,
                ];
            }

            $identificadorProdutoOrigem = $produtoSnapshot['identificadores_saft'] ?? [];
            $produtoSnapshotId = $produtoSnapshot['id'] ?? null;
            $productCode = null;
            if (($identificadorProdutoOrigem['algoritmo'] ?? null) === IdentificadorHistoricoSafT::VERSAO
                && preg_match('/^P[a-f0-9]{59}$/', (string) ($identificadorProdutoOrigem['product_code'] ?? ''))) {
                $productCode = $identificadorProdutoOrigem['product_code'];
            } elseif ($produtoSnapshotId !== null
                && array_key_exists('codigo', $produtoSnapshot)
                && array_key_exists('descricao', $produtoSnapshot)
                && array_key_exists('unidade', $produtoSnapshot)
                && (! ($documento instanceof NotaCreditoDebito && $documento->tipo === 'credito') || $produtoOrigemSnapshot !== null)) {
                $productCode = IdentificadorHistoricoSafT::productCode((int) $documento->empresa_id, $produtoSnapshot);
            }

            $produtoSnapshot['identificadores_saft'] = [
                'algoritmo' => IdentificadorHistoricoSafT::VERSAO,
                'product_code' => $productCode,
            ];

            return [
                'linha_id' => $linhaOriginal?->id,
                'fatura_linha_id' => $linha->fatura_linha_id ?? null,
                'tipo_ajuste' => $linha->tipo_ajuste ?? null,
                'produto' => $produtoSnapshot,
                'descricao' => (string) $linha->descricao,
                'tax_point_date' => $linhaOriginal?->tax_point_date?->format('Y-m-d'),
                'quantidade' => (string) $linha->quantidade,
                'preco_unitario' => (string) $linha->preco_unitario,
                'preco_unitario_base' => (string) ($linha->preco_unitario_base ?? $linha->preco_unitario),
                'taxa_iva' => (string) $linha->taxa_iva,
                'valor_sem_iva' => (string) $linha->valor_sem_iva,
                'valor_iva' => (string) $linha->valor_iva,
                'valor_total' => (string) $linha->valor_total,
                'operation_type' => $linha->operation_type,
                'motivo_isencao' => $codigo !== '' ? [
                    'codigo' => $codigo,
                    'tipo' => $motivo['tipo'] ?? null,
                    'mencao' => $motivo['mencao'] ?? null,
                    'descricao' => $motivo['descricao'] ?? null,
                ] : null,
            ];
        })->values()->all();

        $customerId = null;
        if ($documento instanceof NotaCreditoDebito && $documento->tipo === 'credito') {
            if (isset($adquirenteSnapshot['cliente_id'])) {
                $identificadoresOrigem = is_array($snapshotOrigem['identificadores_saft'] ?? null)
                    ? $snapshotOrigem['identificadores_saft']
                    : [];
                $customerIdOrigem = $identificadoresOrigem['customer_id'] ?? null;
                $customerId = ($identificadoresOrigem['algoritmo'] ?? null) === IdentificadorHistoricoSafT::VERSAO
                    && preg_match('/^C[a-f0-9]{29}$/', (string) $customerIdOrigem)
                    ? $customerIdOrigem
                    : IdentificadorHistoricoSafT::customerId((int) $empresa->id, $adquirenteSnapshot);
            }
        } else {
            $customerId = IdentificadorHistoricoSafT::customerId((int) $empresa->id, $adquirenteSnapshot);
        }

        return [
            'versao' => 4,
            'identificadores_saft' => [
                'algoritmo' => IdentificadorHistoricoSafT::VERSAO,
                'customer_id' => $customerId,
            ],
            'tipo_correcao' => $documento instanceof NotaCreditoDebito ? $documento->tipo_correcao : null,
            'tipo_documento_fiscal' => $documento->tipoDocumentoFiscal(),
            'capturado_em' => now()->toIso8601String(),
            'emitente' => [
                'empresa_id' => (int) $empresa->id,
                'nome_comercial' => $empresa->nome_comercial,
                'nome_legal' => $empresa->nome_legal,
                'nif' => $empresa->nif,
                'numero_registo_comercial' => $empresa->numero_registo_comercial,
                'tax_entity' => $faturacao['saft_tax_entity'],
                'regime_fiscal_empresa' => $empresa->regime_fiscal,
                'morada' => $empresa->morada,
                'municipio' => $empresa->municipio,
                'provincia' => $empresa->provincia,
            ],
            'adquirente' => $adquirenteSnapshot,
            'configuracao_fiscal' => [
                'regime_iva' => $faturacao['regime_iva'],
                'taxa_iva_padrao' => $faturacao['taxa_iva_padrao'],
                'motivos_isencao_ativos' => $faturacao['motivos_isencao_ativos'],
                'taxas_iva_permitidas' => array_values((array) config('faturacao.taxas_iva_permitidas', [])),
                'motivos_isencao_confirmados' => (bool) config('faturacao.motivos_isencao_confirmados', false),
                'codigos_taxa' => (array) config('faturacao.agt.codigos_taxa', []),
                'descricoes_taxa' => (array) config('faturacao.agt.descricoes_taxa', []),
                'motivos_isencao' => (array) config('faturacao.motivos_isencao', []),
                'nd_codigo_nao_sujeicao' => strtoupper(trim((string) config('faturacao.agt.nd_codigo_nao_sujeicao', ''))),
                'nd_mencao_nao_sujeicao' => trim((string) config('faturacao.agt.nd_mencao_nao_sujeicao', '')),
                'regimes_especiais' => [
                    'autofaturacao' => $faturacao['saft_autofaturacao'],
                    'iva_caixa' => $faturacao['saft_iva_caixa'],
                    'faturacao_terceiros' => $faturacao['saft_faturacao_terceiros'],
                    'retencao_iva_terceiros' => $faturacao['saft_retencao_iva_terceiros'],
                ],
                'source_id' => trim((string) config('faturacao.saft_source_id', '')) ?: null,
                'source_billing' => 'P',
            ],
            'linhas' => $snapshotLinhas,
            'documento_origem' => $snapshotOrigem,
        ];
    }
}
