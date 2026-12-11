<?php

namespace Modules\Faturacao\Services;

use Illuminate\Support\Carbon;
use Modules\Core\Models\Empresa;
use Modules\Faturacao\Models\Fatura;
use Modules\Faturacao\Models\NotaCreditoDebito;
use Modules\Faturacao\Models\Recibo;
use Modules\Faturacao\Support\Dinheiro;
use Modules\Faturacao\Support\IdentificadorHistoricoSafT;

/**
 * Auditoria somente de leitura dos snapshots fiscais persistidos.
 * Não reconstrói dados históricos a partir dos cadastros actuais.
 */
class AuditarSnapshotsFiscais
{
    /**
     * @return array{total:int,completos:int,ausentes:int,inconsistentes:int,documentos:list<array{referencia:string,tipo:string,estado:string,problemas:list<string>}>}
     */
    public function auditar(Empresa $empresa, Carbon $inicio, Carbon $fim): array
    {
        $resultado = ['total' => 0, 'completos' => 0, 'ausentes' => 0, 'inconsistentes' => 0, 'documentos' => []];
        $consultas = [
            [Fatura::class, 'emitida', 'factura'],
            [NotaCreditoDebito::class, 'emitida', 'nota'],
            [Recibo::class, ['emitido', 'anulado'], 'recibo'],
        ];

        foreach ($consultas as [$modelo, $estado, $tipo]) {
            $documentos = $modelo::withoutGlobalScopes()
                ->where('empresa_id', $empresa->id)
                ->when(is_array($estado), fn ($q) => $q->whereIn('estado', $estado), fn ($q) => $q->where('estado', $estado))
                ->whereDate('data_emissao', '>=', $inicio->toDateString())
                ->whereDate('data_emissao', '<=', $fim->toDateString())
                ->orderBy('id')
                ->lazy(200);

            foreach ($documentos as $documento) {
                $resultado['total']++;
                $problemas = $this->validarSnapshot(
                    $documento->snapshot_fiscal,
                    $tipo,
                    (int) $documento->empresa_id,
                    (int) $documento->cliente_id,
                    $documento
                );

                if ($documento->snapshot_fiscal === null) {
                    $estadoSnapshot = 'ausente';
                    $resultado['ausentes']++;
                    $problemas = ['Documento legado sem snapshot fiscal; não é possível reconstruir o histórico com segurança.'];
                } elseif ($problemas !== []) {
                    $estadoSnapshot = 'inconsistente';
                    $resultado['inconsistentes']++;
                } else {
                    $estadoSnapshot = 'completo';
                    $resultado['completos']++;
                }

                $resultado['documentos'][] = [
                    'referencia' => (string) ($documento->numero_documento ?: ('#'.$documento->id)),
                    'tipo' => $tipo,
                    'estado' => $estadoSnapshot,
                    'problemas' => $problemas,
                ];
            }
        }

        return $resultado;
    }

    /**
     * @return list<string>
     */
    public function validarSnapshot(?array $snapshot, string $tipo, int $empresaId, int $clienteId, Fatura|NotaCreditoDebito|Recibo|null $documento = null): array
    {
        if ($snapshot === null) {
            return ['Snapshot fiscal ausente.'];
        }

        $problemas = [];
        $versaoEsperada = $tipo === 'recibo' ? 2 : 4;

        if (($snapshot['versao'] ?? null) !== $versaoEsperada) {
            $problemas[] = "Versão de snapshot inesperada; esperada {$versaoEsperada}.";
        }

        $emitente = is_array($snapshot['emitente'] ?? null) ? $snapshot['emitente'] : [];
        $adquirente = is_array($snapshot['adquirente'] ?? null) ? $snapshot['adquirente'] : [];
        $empresaSnapshotId = (int) ($emitente['empresa_id'] ?? 0);

        if ((int) ($emitente['empresa_id'] ?? 0) !== $empresaId) {
            $problemas[] = 'O identificador da empresa no snapshot não corresponde ao documento.';
        }

        if ((int) ($adquirente['cliente_id'] ?? 0) !== $clienteId) {
            $problemas[] = 'O identificador do cliente no snapshot não corresponde ao documento.';
        }

        $identificadores = is_array($snapshot['identificadores_saft'] ?? null) ? $snapshot['identificadores_saft'] : [];
        if (($identificadores['algoritmo'] ?? null) !== IdentificadorHistoricoSafT::VERSAO) {
            $problemas[] = 'O snapshot não contém a versão de algoritmo de identificadores SAF-T suportada.';
        }
        $customerId = (string) ($identificadores['customer_id'] ?? '');
        if (! preg_match('/^C[a-f0-9]{29}$/', $customerId)) {
            $problemas[] = 'O snapshot não contém um CustomerID histórico válido.';
        } elseif (isset($adquirente['cliente_id'])
            && $customerId !== IdentificadorHistoricoSafT::customerId($empresaSnapshotId, $adquirente)) {
            $problemas[] = 'O CustomerID histórico não corresponde à identidade congelada do adquirente.';
        }

        foreach (['nome', 'nif', 'morada'] as $campo) {
            if (! array_key_exists($campo, $adquirente)) {
                $problemas[] = "O snapshot do adquirente não contém o campo {$campo}.";
            }
        }

        $nomeEmitente = trim((string) (($emitente['nome_legal'] ?? null) ?: ($emitente['nome_comercial'] ?? '')));
        $nifEmitente = trim((string) ($emitente['nif'] ?? ''));
        $moradaEmitente = trim((string) ($emitente['morada'] ?? ''));
        $municipioEmitente = trim((string) ($emitente['municipio'] ?? ''));
        if ($nomeEmitente === '' || mb_strlen($nomeEmitente) > 200) {
            $problemas[] = 'O snapshot do emitente não contém nome legal/comercial válido para CompanyName.';
        }
        if (! preg_match('/^[0-9]{10,15}$/', $nifEmitente)) {
            $problemas[] = 'O snapshot do emitente não contém NIF válido para TaxRegistrationNumber.';
        }
        if ($moradaEmitente === '' || mb_strlen($moradaEmitente) > 200
            || $municipioEmitente === '' || mb_strlen($municipioEmitente) > 50) {
            $problemas[] = 'O snapshot do emitente não contém morada e município válidos para CompanyAddress.';
        }
        foreach (['numero_registo_comercial' => 50, 'tax_entity' => 20] as $campo => $limite) {
            $valor = trim((string) ($emitente[$campo] ?? ''));
            if ($valor === '' || mb_strlen($valor) > $limite) {
                $problemas[] = "O snapshot do emitente não contém {$campo} válido para o cabeçalho SAF-T.";
            }
        }

        $paisAdquirente = strtoupper(trim((string) ($adquirente['pais'] ?? '')));
        $paisAdquirente = $paisAdquirente === 'ANGOLA' ? 'AO' : $paisAdquirente;
        if (! preg_match('/^[A-Z]{2}$/', $paisAdquirente)) {
            $problemas[] = 'O país do adquirente no snapshot não é um código ISO de duas letras.';
        }
        if (trim((string) ($adquirente['nif'] ?? '')) === '' && $paisAdquirente !== 'AO') {
            $problemas[] = 'O adquirente estrangeiro não tem identificação fiscal; não pode usar o NIF genérico reservado a compradores domésticos.';
        }

        foreach (['morada_detalhe', 'morada_cidade', 'pais'] as $campo) {
            if (! array_key_exists($campo, $adquirente)
                || $adquirente[$campo] === null
                || trim((string) $adquirente[$campo]) === '') {
                $problemas[] = "O snapshot do adquirente não contém {$campo}, obrigatório no MasterFiles.Customer.";
            }
        }

        if (! array_key_exists('saft_self_billing_indicator', $adquirente)
            || $adquirente['saft_self_billing_indicator'] === null) {
            $problemas[] = 'O snapshot do adquirente não contém saft_self_billing_indicator, obrigatório no MasterFiles.Customer.';
        }
        $indicadorAutofaturacao = $adquirente['saft_self_billing_indicator'] ?? null;
        if (! in_array($indicadorAutofaturacao, [0, 1, false, true, '0', '1'], true)) {
            $problemas[] = 'O indicador de autofaturação do adquirente não tem valor booleano explícito.';
        } elseif ((int) $indicadorAutofaturacao === 1) {
            $problemas[] = 'A autofaturação do adquirente ainda não está suportada no fluxo fiscal.';
        }

        $accountId = trim((string) ($adquirente['saft_account_id'] ?? '')) ?: 'Desconhecido';
        $nifAdquirente = trim((string) ($adquirente['nif'] ?? ''));
        $nomeAdquirente = trim((string) ($adquirente['nome'] ?? ''));
        $moradaAdquirente = trim((string) ($adquirente['morada_detalhe'] ?? ''));
        $cidadeAdquirente = trim((string) ($adquirente['morada_cidade'] ?? ''));
        $limitesAdquirente = [
            'nome' => [200, $nomeAdquirente],
            'nif' => [20, $nifAdquirente !== '' ? $nifAdquirente : '999999999'],
            'morada_detalhe' => [200, $moradaAdquirente],
            'morada_cidade' => [50, $cidadeAdquirente],
            'morada_codigo_postal' => [20, trim((string) ($adquirente['morada_codigo_postal'] ?? ''))],
            'morada_provincia' => [50, trim((string) ($adquirente['morada_provincia'] ?? ''))],
            'telefone' => [20, trim((string) ($adquirente['telefone'] ?? ''))],
            'email' => [60, trim((string) ($adquirente['email'] ?? ''))],
            'saft_account_id' => [30, $accountId],
        ];
        foreach ($limitesAdquirente as $campo => [$limite, $valor]) {
            if (mb_strlen($valor) > $limite) {
                $problemas[] = "O campo {$campo} do adquirente excede o limite de {$limite} caracteres do SAF-T.";
            }
        }
        if (! preg_match('~^(?:[0-9A-Za-z/._+*-]*|Desconhecido)$~', $accountId)) {
            $problemas[] = 'O AccountID do adquirente não respeita o padrão permitido pelo SAF-T.';
        }

        $configuracaoFiscal = is_array($snapshot['configuracao_fiscal'] ?? null) ? $snapshot['configuracao_fiscal'] : [];
        if (trim((string) ($configuracaoFiscal['source_id'] ?? '')) === ''
            || ($configuracaoFiscal['source_billing'] ?? null) !== 'P') {
            $problemas[] = 'O snapshot não contém SourceID/SourceBilling válidos.';
        }
        $regimesEspeciais = is_array($configuracaoFiscal['regimes_especiais'] ?? null) ? $configuracaoFiscal['regimes_especiais'] : [];
        foreach (['autofaturacao', 'iva_caixa', 'faturacao_terceiros', 'retencao_iva_terceiros'] as $indicador) {
            if (! array_key_exists($indicador, $regimesEspeciais) || ! is_bool($regimesEspeciais[$indicador])) {
                $problemas[] = "O snapshot não contém declaração explícita do regime especial {$indicador}.";
            }
        }

        foreach (['codigos_taxa', 'descricoes_taxa', 'motivos_isencao'] as $mapaFiscal) {
            if (! is_array($configuracaoFiscal[$mapaFiscal] ?? null)) {
                $problemas[] = "O snapshot não congelou o mapa fiscal {$mapaFiscal}.";
            }
        }
        if (($snapshot['tipo_documento_fiscal'] ?? null) === 'ND'
            && (trim((string) ($configuracaoFiscal['nd_codigo_nao_sujeicao'] ?? '')) === ''
                || trim((string) ($configuracaoFiscal['nd_mencao_nao_sujeicao'] ?? '')) === '')) {
            $problemas[] = 'A nota de débito não congelou o código e a menção de não sujeição.';
        }

        if ($tipo === 'recibo') {
            $dadosDocumento = is_array($snapshot['documento'] ?? null) ? $snapshot['documento'] : [];
            $campos = [
                'tipo', 'numero', 'data_emissao', 'data_pagamento', 'estado',
                'valor', 'moeda', 'meio_pagamento', 'saft_payment_mechanism',
                'alocacoes_fiscais',
            ];
            foreach ($campos as $campo) {
                if (! array_key_exists($campo, $dadosDocumento)) {
                    $problemas[] = "O snapshot do recibo não contém o campo {$campo}.";
                }
            }

            if ($documento instanceof Recibo) {
                $valoresAtuais = [
                    'tipo' => $documento->tipoDocumentoFiscal(),
                    'numero' => (string) $documento->numero_documento,
                    'data_emissao' => $documento->data_emissao?->format('Y-m-d'),
                    'data_pagamento' => $documento->data_pagamento?->format('Y-m-d'),
                    'estado' => $documento->estado,
                    'valor' => (string) $documento->valor,
                    'moeda' => (string) $documento->moeda,
                    'meio_pagamento' => $documento->meio_pagamento,
                    'saft_payment_mechanism' => $documento->saft_payment_mechanism,
                ];

                foreach ($valoresAtuais as $campo => $valorActual) {
                    if (array_key_exists($campo, $dadosDocumento)
                        && (string) ($dadosDocumento[$campo] ?? '') !== (string) ($valorActual ?? '')) {
                        $problemas[] = "O campo {$campo} do snapshot do recibo difere do documento persistido.";
                    }
                }

                if (($dadosDocumento['alocacoes_fiscais'] ?? null) !== $documento->alocacoes_fiscais) {
                    $problemas[] = 'As alocações fiscais do snapshot do recibo diferem das alocações persistidas.';
                }
            }
        } else {
            if (! is_array($snapshot['linhas'] ?? null)) {
                $problemas[] = 'O snapshot não contém a lista de linhas.';
            } else {
                foreach ($snapshot['linhas'] as $indice => $linha) {
                    if (! is_array($linha) || ! is_array($linha['produto'] ?? null)) {
                        $problemas[] = "A linha {$indice} não contém a estrutura de produto.";

                        continue;
                    }

                    $identificadorProduto = is_array($linha['produto']['identificadores_saft'] ?? null)
                        ? $linha['produto']['identificadores_saft']
                        : [];
                    if (($identificadorProduto['algoritmo'] ?? null) !== IdentificadorHistoricoSafT::VERSAO) {
                        $problemas[] = "A linha {$indice} não contém a versão de algoritmo SAF-T do produto.";
                    }
                    $productCode = $identificadorProduto['product_code'] ?? null;
                    if (($linha['produto']['id'] ?? null) !== null && ! preg_match('/^P[a-f0-9]{59}$/', (string) $productCode)) {
                        $problemas[] = "A linha {$indice} não contém um ProductCode histórico válido.";
                    } elseif (($linha['produto']['id'] ?? null) !== null
                        && $productCode !== IdentificadorHistoricoSafT::productCode($empresaSnapshotId, $linha['produto'])) {
                        $problemas[] = "O ProductCode histórico da linha {$indice} não corresponde à identidade congelada do produto.";
                    }
                    if (($linha['produto']['id'] ?? null) === null && $productCode !== null) {
                        $problemas[] = "A linha {$indice} sem produto não pode conter ProductCode.";
                    }

                    if (($linha['produto']['id'] ?? null) === null) {
                        $problemas[] = "A linha {$indice} não está associada a um produto do catálogo; ProductCode é obrigatório no SAF-T.";
                    }
                    if (! in_array($linha['produto']['saft_product_type'] ?? null, ['P', 'S', 'O', 'E', 'I'], true)) {
                        $problemas[] = "A linha {$indice} não contém ProductType válido no snapshot.";
                    }
                    $descricaoProduto = trim((string) ($linha['produto']['descricao'] ?? ''));
                    $numeroCodigoProduto = trim((string) ($linha['produto']['saft_product_number_code'] ?? ''));
                    $unidadeProduto = trim((string) ($linha['produto']['unidade'] ?? ''));
                    if ($descricaoProduto === '' || mb_strlen($descricaoProduto) > 200) {
                        $problemas[] = "A linha {$indice} não contém ProductDescription válida (máximo 200 caracteres).";
                    }
                    if ($numeroCodigoProduto === '' || mb_strlen($numeroCodigoProduto) > 60) {
                        $problemas[] = "A linha {$indice} não contém ProductNumberCode válido (máximo 60 caracteres).";
                    }
                    if ($unidadeProduto === '' || mb_strlen($unidadeProduto) > 20) {
                        $problemas[] = "A linha {$indice} não contém UnitOfMeasure válida (máximo 20 caracteres).";
                    }
                    if (! preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', (string) ($linha['tax_point_date'] ?? ''))) {
                        $problemas[] = "A linha {$indice} não contém TaxPointDate válido no snapshot.";
                    }

                    $taxaLinha = (float) ($linha['taxa_iva'] ?? 0);
                    if ($taxaLinha > 0) {
                        $chaveTaxa = number_format($taxaLinha, 2, '.', '');
                        $codigoTaxa = $configuracaoFiscal['codigos_taxa'][$chaveTaxa] ?? null;
                        if (! is_string($codigoTaxa)
                            || trim((string) ($configuracaoFiscal['descricoes_taxa'][$codigoTaxa] ?? '')) === '') {
                            $problemas[] = "A linha {$indice} não tem código e descrição de imposto congelados para a taxa {$chaveTaxa}.";
                        }
                    } elseif (($snapshot['tipo_documento_fiscal'] ?? null) === 'ND') {
                        $codigoNaoSujeicao = trim((string) ($configuracaoFiscal['nd_codigo_nao_sujeicao'] ?? ''));
                        $mencaoNaoSujeicao = trim((string) ($configuracaoFiscal['nd_mencao_nao_sujeicao'] ?? ''));
                        if (! preg_match('/^(M[0-9]{2})+$/', $codigoNaoSujeicao)
                            || mb_strlen($mencaoNaoSujeicao) < 6 || mb_strlen($mencaoNaoSujeicao) > 60) {
                            $problemas[] = "A linha {$indice} não tem código/menção de não sujeição congelados para a nota de débito.";
                        }
                    } else {
                        $motivo = strtoupper(trim((string) ($linha['motivo_isencao']['codigo'] ?? '')));
                        $motivosDisponiveis = (array) ($configuracaoFiscal['motivos_isencao'] ?? []);
                        $mencao = trim((string) ($linha['motivo_isencao']['mencao'] ?? ''));
                        if ($motivo === '' || ! isset($motivosDisponiveis[$motivo])
                            || ! preg_match('/^(M[0-9]{2})+$/', $motivo)
                            || mb_strlen($mencao) < 6 || mb_strlen($mencao) > 60) {
                            $problemas[] = "A linha {$indice} não tem motivo de isenção/não sujeição congelado e válido.";
                        }
                    }

                    foreach (['id', 'codigo', 'descricao', 'unidade'] as $campo) {
                        if (! array_key_exists($campo, $linha['produto'])) {
                            $problemas[] = "A estrutura de produto da linha {$indice} não contém {$campo}.";
                        }
                    }

                    foreach (['descricao', 'quantidade', 'preco_unitario', 'preco_unitario_base', 'taxa_iva', 'valor_sem_iva', 'valor_iva', 'valor_total', 'operation_type', 'motivo_isencao'] as $campo) {
                        if (! array_key_exists($campo, $linha)) {
                            $problemas[] = "A linha {$indice} não contém {$campo}.";
                        }
                    }
                }
            }
        }

        if ($tipo === 'nota' && $documento instanceof NotaCreditoDebito) {
            $problemas = array_merge($problemas, $this->validarNotaPersistida($snapshot, $documento));
        }

        return array_values(array_unique($problemas));
    }

    /**
     * Compara apenas os dados efectivamente congelados no snapshot da nota.
     * Não consulta cadastros actuais nem tenta reconstruir campos históricos.
     *
     * @return list<string>
     */
    private function validarNotaPersistida(array $snapshot, NotaCreditoDebito $nota): array
    {
        $problemas = [];

        if (($snapshot['tipo_documento_fiscal'] ?? null) !== $nota->tipoDocumentoFiscal()) {
            $problemas[] = 'O tipo documental do snapshot da nota difere do documento persistido.';
        }

        if (($snapshot['tipo_correcao'] ?? null) !== $nota->tipo_correcao) {
            $problemas[] = 'A intenção fiscal do snapshot da nota difere de tipo_correcao persistido.';
        }

        $linhasSnapshot = $snapshot['linhas'] ?? null;
        if (! is_array($linhasSnapshot)) {
            return $problemas;
        }

        if (! $nota->relationLoaded('linhas')) {
            $nota->load(['linhas']);
        }

        $linhasPersistidas = $nota->linhas->values();

        if (count($linhasSnapshot) !== $linhasPersistidas->count()) {
            $problemas[] = 'A quantidade de linhas do snapshot da nota difere das linhas persistidas.';

            return $problemas;
        }

        foreach ($linhasPersistidas as $indice => $linha) {
            $congelada = $linhasSnapshot[$indice] ?? null;
            if (! is_array($congelada)) {
                $problemas[] = "A linha {$indice} do snapshot da nota não tem uma estrutura válida.";

                continue;
            }

            $identificadorLinha = $nota->tipo === 'credito'
                ? $linha->fatura_linha_id
                : $linha->id;

            if ((string) ($congelada['linha_id'] ?? '') !== (string) ($identificadorLinha ?? '')) {
                $problemas[] = "A identidade da linha {$indice} do snapshot da nota difere da linha persistida.";
            }

            if ((string) ($congelada['fatura_linha_id'] ?? '') !== (string) ($linha->fatura_linha_id ?? '')) {
                $problemas[] = "A linha {$indice} do snapshot da nota referencia uma linha de factura diferente.";
            }

            if (($congelada['tipo_ajuste'] ?? null) !== $linha->tipo_ajuste) {
                $problemas[] = "O tipo de ajuste da linha {$indice} do snapshot difere do registo persistido.";
            }

            if ((string) ($congelada['produto']['id'] ?? '') !== (string) ($linha->produto_id ?? '')) {
                $problemas[] = "O produto da linha {$indice} do snapshot da nota difere do registo persistido.";
            }

            foreach (['descricao' => 'descricao', 'operation_type' => 'operation_type'] as $campoSnapshot => $campoModelo) {
                if ((string) ($congelada[$campoSnapshot] ?? '') !== (string) ($linha->{$campoModelo} ?? '')) {
                    $problemas[] = "O campo {$campoSnapshot} da linha {$indice} do snapshot da nota difere do registo persistido.";
                }
            }

            foreach ([
                'quantidade' => 'milesimos',
                'preco_unitario' => 'centimos',
                'preco_unitario_base' => 'centimos',
                'taxa_iva' => 'pontosBase',
                'valor_sem_iva' => 'centimos',
                'valor_iva' => 'centimos',
                'valor_total' => 'centimos',
            ] as $campo => $conversor) {
                try {
                    $valorSnapshot = Dinheiro::$conversor($congelada[$campo] ?? null);
                    $valorPersistido = Dinheiro::$conversor(
                        $campo === 'preco_unitario_base'
                            ? ($linha->preco_unitario_base ?? $linha->preco_unitario)
                            : $linha->{$campo}
                    );
                } catch (\\InvalidArgumentException) {
                    $problemas[] = "O campo {$campo} da linha {$indice} não pode ser comparado com segurança.";

                    continue;
                }

                if ($valorSnapshot !== $valorPersistido) {
                    $problemas[] = "O campo {$campo} da linha {$indice} do snapshot da nota difere do registo persistido.";
                }
            }

            $dataPersistida = $linha->tax_point_date?->format('Y-m-d');
            if ((string) ($congelada['tax_point_date'] ?? '') !== (string) ($dataPersistida ?? '')) {
                $problemas[] = "A TaxPointDate da linha {$indice} do snapshot da nota difere do registo persistido.";
            }

            $motivoSnapshot = strtoupper(trim((string) ($congelada['motivo_isencao']['codigo'] ?? '')));
            $motivoPersistido = strtoupper(trim((string) ($linha->motivo_isencao ?? '')));
            if ($motivoSnapshot !== $motivoPersistido) {
                $problemas[] = "O motivo de isenção da linha {$indice} do snapshot da nota difere do registo persistido.";
            }
        }

        return $problemas;
    }
}
