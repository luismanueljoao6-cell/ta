<?php

namespace Modules\Faturacao\Tests\Unit;

use Illuminate\Database\Eloquent\Collection;
use Modules\Faturacao\Models\NotaCreditoDebito;
use Modules\Faturacao\Models\NotaCreditoDebitoLinha;
use Modules\Faturacao\Models\Recibo;
use Modules\Faturacao\Services\AuditarSnapshotsFiscais;
use Modules\Faturacao\Support\IdentificadorHistoricoSafT;
use Tests\TestCase;

class AuditarSnapshotsFiscaisTest extends TestCase
{
    private function snapshotCompleto(int $empresaId = 7, int $clienteId = 11): array
    {
        $adquirente = [
            'cliente_id' => $clienteId,
            'nome' => 'Cliente',
            'nif' => '5001636863',
            'pais' => 'AO',
            'morada' => 'Luanda',
            'saft_account_id' => null,
            'morada_detalhe' => 'Rua de Teste, 1',
            'morada_cidade' => 'Luanda',
            'morada_codigo_postal' => null,
            'morada_provincia' => 'Luanda',
            'telefone' => null,
            'email' => null,
            'saft_self_billing_indicator' => false,
        ];

        $produto = [
            'id' => 4,
            'codigo' => 'P-1',
            'descricao' => 'Serviço',
            'unidade' => 'UN',
            'saft_product_type' => 'S',
            'saft_product_number_code' => 'SVC-1',
        ];
        $produto['identificadores_saft'] = [
            'algoritmo' => IdentificadorHistoricoSafT::VERSAO,
            'product_code' => IdentificadorHistoricoSafT::productCode($empresaId, $produto),
        ];

        return [
            'versao' => 4,
            'tipo_documento_fiscal' => 'FT',
            'identificadores_saft' => [
                'algoritmo' => IdentificadorHistoricoSafT::VERSAO,
                'customer_id' => IdentificadorHistoricoSafT::customerId($empresaId, $adquirente),
            ],
            'emitente' => [
                'empresa_id' => $empresaId,
                'nome_legal' => 'Empresa de Teste',
                'nome_comercial' => 'Empresa de Teste',
                'nif' => '5001636863',
                'numero_registo_comercial' => 'RC-'.$empresaId,
                'morada' => 'Rua de Teste, 1',
                'municipio' => 'Luanda',
                'provincia' => 'Luanda',
                'tax_entity' => '1',
            ],
            'adquirente' => $adquirente,
            'configuracao_fiscal' => [
                'source_id' => 'Teste',
                'source_billing' => 'P',
                'codigos_taxa' => ['14.00' => 'NOR'],
                'descricoes_taxa' => ['NOR' => 'Taxa normal', 'NS' => 'Não sujeito', 'ISE' => 'Isento'],
                'motivos_isencao' => [],
                'nd_codigo_nao_sujeicao' => '',
                'nd_mencao_nao_sujeicao' => '',
                'regimes_especiais' => [
                    'autofaturacao' => false,
                    'iva_caixa' => false,
                    'faturacao_terceiros' => false,
                    'retencao_iva_terceiros' => false,
                ],
            ],
            'linhas' => [[
                'produto' => $produto,
                'descricao' => 'Serviço',
                'tax_point_date' => '2026-12-03',
                'quantidade' => '1',
                'preco_unitario' => '100.00',
                'preco_unitario_base' => '100.00',
                'taxa_iva' => '14.00',
                'valor_sem_iva' => '100.00',
                'valor_iva' => '14.00',
                'valor_total' => '114.00',
                'operation_type' => 'SG',
                'motivo_isencao' => null,
            ]],
        ];
    }

    private function snapshotRecibo(int $empresaId = 7, int $clienteId = 11): array
    {
        $snapshot = $this->snapshotCompleto($empresaId, $clienteId);
        $snapshot['versao'] = 2;
        unset($snapshot['linhas']);
        $snapshot['documento'] = [
            'tipo' => 'RC',
            'numero' => 'RC A2026/1',
            'data_emissao' => '2026-12-03',
            'data_pagamento' => '2026-12-03',
            'estado' => 'emitido',
            'valor' => '50.00',
            'moeda' => 'AOA',
            'meio_pagamento' => 'transferencia',
            'saft_payment_mechanism' => 'TB',
            'alocacoes_fiscais' => [],
        ];

        return $snapshot;
    }

    public function test_identifica_snapshot_de_fatura_completo(): void
    {
        $snapshot = $this->snapshotCompleto();

        $this->assertSame([], app(AuditarSnapshotsFiscais::class)->validarSnapshot($snapshot, 'factura', 7, 11));
    }

    public function test_detecta_indicador_de_autofaturacao_ausente_sem_rejeitar_false(): void
    {
        $snapshot = $this->snapshotCompleto();
        unset($snapshot['adquirente']['saft_self_billing_indicator']);

        $problemas = app(AuditarSnapshotsFiscais::class)->validarSnapshot($snapshot, 'factura', 7, 11);

        $this->assertContains(
            'O snapshot do adquirente não contém saft_self_billing_indicator, obrigatório no MasterFiles.Customer.',
            $problemas
        );
    }

    public function test_detecta_emitente_sem_nif_valido_no_snapshot_historico(): void
    {
        $snapshot = $this->snapshotCompleto();
        $snapshot['emitente']['nif'] = '';

        $problemas = app(AuditarSnapshotsFiscais::class)->validarSnapshot($snapshot, 'factura', 7, 11);

        $this->assertContains('O snapshot do emitente não contém NIF válido para TaxRegistrationNumber.', $problemas);
    }

    public function test_detecta_adquirente_estrangeiro_sem_identificacao_fiscal(): void
    {
        $snapshot = $this->snapshotCompleto();
        $snapshot['adquirente']['pais'] = 'PT';
        $snapshot['adquirente']['nif'] = '';
        $snapshot['identificadores_saft']['customer_id'] = IdentificadorHistoricoSafT::customerId(7, $snapshot['adquirente']);

        $problemas = app(AuditarSnapshotsFiscais::class)->validarSnapshot($snapshot, 'factura', 7, 11);

        $this->assertContains('O adquirente estrangeiro não tem identificação fiscal; não pode usar o NIF genérico reservado a compradores domésticos.', $problemas);
    }

    public function test_detecta_unidade_de_medida_vazia_no_produto_historico(): void
    {
        $snapshot = $this->snapshotCompleto();
        $snapshot['linhas'][0]['produto']['unidade'] = '';

        $problemas = app(AuditarSnapshotsFiscais::class)->validarSnapshot($snapshot, 'factura', 7, 11);

        $this->assertStringContainsString('UnitOfMeasure válida', implode(' ', $problemas));
    }

    public function test_bloqueia_autofaturacao_nao_suportada_no_snapshot(): void
    {
        $snapshot = $this->snapshotCompleto();
        $snapshot['adquirente']['saft_self_billing_indicator'] = true;
        $snapshot['identificadores_saft']['customer_id'] = IdentificadorHistoricoSafT::customerId(7, $snapshot['adquirente']);

        $problemas = app(AuditarSnapshotsFiscais::class)->validarSnapshot($snapshot, 'factura', 7, 11);

        $this->assertContains('A autofaturação do adquirente ainda não está suportada no fluxo fiscal.', $problemas);
    }

    public function test_detecta_identidade_de_empresa_e_cliente_incoerente(): void
    {
        $snapshot = $this->snapshotCompleto(8, 12);

        $erros = app(AuditarSnapshotsFiscais::class)->validarSnapshot($snapshot, 'nota', 7, 11);

        $this->assertContains('O identificador da empresa no snapshot não corresponde ao documento.', $erros);
        $this->assertContains('O identificador do cliente no snapshot não corresponde ao documento.', $erros);
    }

    public function test_detecta_customer_id_valido_em_formato_mas_incorreto_para_a_identidade(): void
    {
        $snapshot = $this->snapshotCompleto();
        $snapshot['identificadores_saft']['customer_id'] = 'C'.str_repeat('0', 29);

        $problemas = app(AuditarSnapshotsFiscais::class)->validarSnapshot($snapshot, 'factura', 7, 11);

        $this->assertContains('O CustomerID histórico não corresponde à identidade congelada do adquirente.', $problemas);
    }

    public function test_identifica_snapshot_de_recibo_completo(): void
    {
        $snapshot = $this->snapshotRecibo();

        $this->assertSame([], app(AuditarSnapshotsFiscais::class)->validarSnapshot($snapshot, 'recibo', 7, 11));
    }

    public function test_detecta_divergencias_dos_campos_do_recibo(): void
    {
        $recibo = new Recibo;
        $recibo->tipo_documento = 'RC';
        $recibo->numero_documento = 'RC A2026/2';
        $recibo->data_emissao = '2026-12-04';
        $recibo->data_pagamento = '2026-12-03';
        $recibo->saft_payment_mechanism = 'TB';
        $recibo->alocacoes_fiscais = [];
        $recibo->estado = 'anulado';
        $recibo->valor = '75.00';
        $recibo->moeda = 'AOA';
        $recibo->meio_pagamento = 'dinheiro';

        $erros = app(AuditarSnapshotsFiscais::class)->validarSnapshot($this->snapshotRecibo(), 'recibo', 7, 11, $recibo);

        $this->assertCount(5, $erros);
        $this->assertStringContainsString('numero', $erros[0]);
        $this->assertStringContainsString('data_emissao', $erros[1]);
        $this->assertStringContainsString('estado', $erros[2]);
        $this->assertStringContainsString('valor', $erros[3]);
        $this->assertStringContainsString('meio_pagamento', $erros[4]);
    }

    public function test_detecta_campos_ausentes_na_estrutura_historica_da_linha(): void
    {
        $snapshot = $this->snapshotCompleto();
        unset($snapshot['linhas'][0]['produto']['descricao']);
        unset($snapshot['linhas'][0]['quantidade']);
        unset($snapshot['linhas'][0]['operation_type']);
        unset($snapshot['linhas'][0]['tax_point_date']);

        $erros = app(AuditarSnapshotsFiscais::class)->validarSnapshot($snapshot, 'factura', 7, 11);

        $this->assertContains('A estrutura de produto da linha 0 não contém descricao.', $erros);
        $this->assertContains('A linha 0 não contém quantidade.', $erros);
        $this->assertContains('A linha 0 não contém operation_type.', $erros);
        $this->assertContains('A linha 0 não contém TaxPointDate válido no snapshot.', $erros);
    }

    public function test_reconcilia_snapshot_de_nota_de_credito_com_linha_persistida(): void
    {
        $snapshot = $this->snapshotCompleto();
        $snapshot['tipo_documento_fiscal'] = 'NC';
        $snapshot['tipo_correcao'] = 'rectificacao';
        $snapshot['linhas'][0]['linha_id'] = 21;
        $snapshot['linhas'][0]['fatura_linha_id'] = 21;
        $snapshot['linhas'][0]['tipo_ajuste'] = 'quantidade';

        $linha = new NotaCreditoDebitoLinha([
            'produto_id' => 4,
            'fatura_linha_id' => 21,
            'tipo_ajuste' => 'quantidade',
            'descricao' => 'Serviço',
            'quantidade' => '1.000',
            'preco_unitario' => '100.00',
            'preco_unitario_base' => '100.00',
            'taxa_iva' => '14.00',
            'valor_sem_iva' => '100.00',
            'valor_iva' => '14.00',
            'valor_total' => '114.00',
            'operation_type' => 'SG',
            'tax_point_date' => '2026-12-03',
            'motivo_isencao' => null,
            'ordem' => 1,
        ]);

        $nota = new NotaCreditoDebito;
        $nota->tipo = 'credito';
        $nota->tipo_correcao = 'rectificacao';
        $nota->setRelation('linhas', new \Illuminate\Database\Eloquent\Collection([$linha]));

        $problemas = app(AuditarSnapshotsFiscais::class)->validarSnapshot($snapshot, 'nota', 7, 11, $nota);

        $this->assertSame([], $problemas);
    }

    public function test_detecta_divergencias_entre_snapshot_e_linhas_persistidas_de_nc_e_nd(): void
    {
        $casos = [
            ['tipo' => 'credito', 'tipo_documento' => 'NC', 'correcao' => 'rectificacao', 'linha_id' => 21, 'fatura_linha_id' => 21, 'tipo_ajuste' => 'quantidade'],
            ['tipo' => 'debito', 'tipo_documento' => 'ND', 'correcao' => null, 'linha_id' => 31, 'fatura_linha_id' => null, 'tipo_ajuste' => null],
        ];

        foreach ($casos as $caso) {
            $snapshot = $this->snapshotCompleto();
            $snapshot['tipo_documento_fiscal'] = $caso['tipo_documento'];
            $snapshot['tipo_correcao'] = $caso['correcao'];
            $snapshot['linhas'][0]['linha_id'] = $caso['linha_id'];
            $snapshot['linhas'][0]['fatura_linha_id'] = $caso['fatura_linha_id'];
            $snapshot['linhas'][0]['tipo_ajuste'] = $caso['tipo_ajuste'];

            if ($caso['tipo_documento'] === 'ND') {
                $snapshot['configuracao_fiscal']['nd_codigo_nao_sujeicao'] = 'M99';
                $snapshot['configuracao_fiscal']['nd_mencao_nao_sujeicao'] = 'Operação não sujeita';
            }

            $linha = new NotaCreditoDebitoLinha([
                'produto_id' => 4,
                'fatura_linha_id' => $caso['fatura_linha_id'],
                'tipo_ajuste' => $caso['tipo_ajuste'],
                'descricao' => 'Serviço alterado',
                'quantidade' => '1.000',
                'preco_unitario' => '100.00',
                'preco_unitario_base' => '100.00',
                'taxa_iva' => '14.00',
                'valor_sem_iva' => '100.00',
                'valor_iva' => '14.00',
                'valor_total' => '114.00',
                'operation_type' => 'SG',
                'tax_point_date' => '2026-12-03',
                'motivo_isencao' => null,
                'ordem' => 1,
            ]);
            $linha->id = $caso['linha_id'];

            $nota = new NotaCreditoDebito;
            $nota->tipo = $caso['tipo'];
            $nota->tipo_correcao = $caso['correcao'];
            $nota->setRelation('linhas', new \Illuminate\Database\Eloquent\Collection([$linha]));

            $problemas = app(AuditarSnapshotsFiscais::class)->validarSnapshot($snapshot, 'nota', 7, 11, $nota);

            $this->assertStringContainsString('descricao da linha 0', implode(' ', $problemas));
        }
    }

    public function test_nao_tenta_reconstruir_snapshot_ausente(): void
    {
        $this->assertSame(
            ['Snapshot fiscal ausente.'],
            app(AuditarSnapshotsFiscais::class)->validarSnapshot(null, 'factura', 7, 11)
        );
    }
}
