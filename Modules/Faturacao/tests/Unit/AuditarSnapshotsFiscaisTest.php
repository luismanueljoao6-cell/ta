<?php

namespace Modules\Faturacao\Tests\Unit;

use Modules\Faturacao\Models\Recibo;
use Modules\Faturacao\Services\AuditarSnapshotsFiscais;
use Modules\Faturacao\Support\IdentificadorHistoricoSafT;
use Tests\TestCase;

class AuditarSnapshotsFiscaisTest extends TestCase
{
    public function test_identifica_snapshot_de_fatura_completo(): void
    {
        $snapshot = [
            'versao' => 3,
            'identificadores_saft' => ['algoritmo' => IdentificadorHistoricoSafT::VERSAO, 'customer_id' => IdentificadorHistoricoSafT::customerId(7, ['cliente_id' => 11, 'nome' => 'Cliente', 'nif' => '500000001', 'pais' => 'AO', 'morada' => 'Luanda'])],
            'emitente' => ['empresa_id' => 7],
            'adquirente' => ['cliente_id' => 11, 'nome' => 'Cliente', 'nif' => '500000001', 'pais' => 'AO', 'morada' => 'Luanda'],
            'linhas' => [[
                'produto' => ['id' => 4, 'codigo' => 'P-1', 'descricao' => 'Serviço', 'unidade' => 'un', 'identificadores_saft' => ['algoritmo' => IdentificadorHistoricoSafT::VERSAO, 'product_code' => IdentificadorHistoricoSafT::productCode(7, ['id' => 4, 'codigo' => 'P-1', 'descricao' => 'Serviço', 'unidade' => 'un'])]],
                'descricao' => 'Serviço', 'quantidade' => '1', 'preco_unitario' => '100.00',
                'preco_unitario_base' => '100.00', 'taxa_iva' => '14.00', 'valor_sem_iva' => '100.00',
                'valor_iva' => '14.00', 'valor_total' => '114.00', 'operation_type' => null, 'motivo_isencao' => null,
            ]],
        ];

        $this->assertSame([], app(AuditarSnapshotsFiscais::class)->validarSnapshot($snapshot, 'factura', 7, 11));
    }

    public function test_detecta_identidade_de_empresa_e_cliente_incoerente(): void
    {
        $snapshot = [
            'versao' => 3,
            'identificadores_saft' => ['algoritmo' => IdentificadorHistoricoSafT::VERSAO, 'customer_id' => IdentificadorHistoricoSafT::customerId(7, ['cliente_id' => 11, 'nome' => 'Cliente', 'nif' => null, 'pais' => 'AO', 'morada' => null])],
            'emitente' => ['empresa_id' => 8],
            'adquirente' => ['cliente_id' => 12, 'nome' => 'Cliente', 'nif' => null, 'pais' => 'AO', 'morada' => null],
            'linhas' => [],
        ];

        $erros = app(AuditarSnapshotsFiscais::class)->validarSnapshot($snapshot, 'nota', 7, 11);

        $this->assertCount(2, $erros);
        $this->assertStringContainsString('empresa', $erros[0]);
        $this->assertStringContainsString('cliente', $erros[1]);
    }

    public function test_detecta_customer_id_valido_em_formato_mas_incorreto_para_a_identidade(): void
    {
        $snapshot = [
            'versao' => 3,
            'identificadores_saft' => ['algoritmo' => IdentificadorHistoricoSafT::VERSAO, 'customer_id' => 'C'.str_repeat('a', 29)],
            'emitente' => ['empresa_id' => 7],
            'adquirente' => ['cliente_id' => 11, 'nome' => 'Cliente', 'nif' => '500000001', 'pais' => 'AO', 'morada' => 'Luanda'],
            'linhas' => [],
        ];

        $problemas = app(AuditarSnapshotsFiscais::class)->validarSnapshot($snapshot, 'factura', 7, 11);

        $this->assertContains('O CustomerID histórico não corresponde à identidade congelada do adquirente.', $problemas);
    }

    public function test_identifica_snapshot_de_recibo_completo(): void
    {
        $snapshot = [
            'versao' => 1,
            'identificadores_saft' => ['algoritmo' => IdentificadorHistoricoSafT::VERSAO, 'customer_id' => IdentificadorHistoricoSafT::customerId(7, ['cliente_id' => 11, 'nome' => 'Cliente', 'nif' => null, 'pais' => 'AO', 'morada' => null])],
            'emitente' => ['empresa_id' => 7],
            'adquirente' => ['cliente_id' => 11, 'nome' => 'Cliente', 'nif' => null, 'pais' => 'AO', 'morada' => null],
            'documento' => [
                'tipo' => 'RC', 'numero' => 'RC 2026/1', 'data_emissao' => '2026-12-03',
                'estado' => 'emitido', 'valor' => '50.00', 'moeda' => 'AOA', 'meio_pagamento' => 'transferencia',
            ],
        ];

        $this->assertSame([], app(AuditarSnapshotsFiscais::class)->validarSnapshot($snapshot, 'recibo', 7, 11));
    }

    public function test_detecta_divergencias_dos_campos_do_recibo(): void
    {
        $recibo = new Recibo;
        $recibo->tipo_documento = 'RC';
        $recibo->numero_documento = 'RC 2026/2';
        $recibo->data_emissao = '2026-12-04';
        $recibo->estado = 'anulado';
        $recibo->valor = '75.00';
        $recibo->moeda = 'AOA';
        $recibo->meio_pagamento = 'transferencia';

        $snapshot = [
            'versao' => 1,
            'identificadores_saft' => ['algoritmo' => IdentificadorHistoricoSafT::VERSAO, 'customer_id' => IdentificadorHistoricoSafT::customerId(7, ['cliente_id' => 11, 'nome' => 'Cliente', 'nif' => null, 'pais' => 'AO', 'morada' => null])],
            'emitente' => ['empresa_id' => 7],
            'adquirente' => ['cliente_id' => 11, 'nome' => 'Cliente', 'nif' => null, 'pais' => 'AO', 'morada' => null],
            'documento' => [
                'tipo' => 'RC', 'numero' => 'RC 2026/1', 'data_emissao' => '2026-12-03',
                'estado' => 'emitido', 'valor' => '50.00', 'moeda' => 'AOA', 'meio_pagamento' => 'dinheiro',
            ],
        ];

        $erros = app(AuditarSnapshotsFiscais::class)->validarSnapshot($snapshot, 'recibo', 7, 11, $recibo);

        $this->assertCount(4, $erros);
        $this->assertStringContainsString('numero', $erros[0]);
        $this->assertStringContainsString('data_emissao', $erros[1]);
        $this->assertStringContainsString('valor', $erros[2]);
        $this->assertStringContainsString('meio_pagamento', $erros[3]);
    }

    public function test_detecta_campos_ausentes_na_estrutura_historica_da_linha(): void
    {
        $snapshot = [
            'versao' => 3,
            'identificadores_saft' => ['algoritmo' => IdentificadorHistoricoSafT::VERSAO, 'customer_id' => IdentificadorHistoricoSafT::customerId(7, ['cliente_id' => 11, 'nome' => 'Cliente', 'nif' => null, 'pais' => 'AO', 'morada' => null])],
            'emitente' => ['empresa_id' => 7],
            'adquirente' => ['cliente_id' => 11, 'nome' => 'Cliente', 'nif' => null, 'morada' => null],
            'linhas' => [[
                'produto' => ['id' => null, 'codigo' => null, 'identificadores_saft' => ['algoritmo' => IdentificadorHistoricoSafT::VERSAO, 'product_code' => null]],
                'descricao' => 'Serviço',
            ]],
        ];

        $erros = app(AuditarSnapshotsFiscais::class)->validarSnapshot($snapshot, 'factura', 7, 11);

        $this->assertContains('A estrutura de produto da linha 0 não contém descricao.', $erros);
        $this->assertContains('A linha 0 não contém quantidade.', $erros);
        $this->assertContains('A linha 0 não contém operation_type.', $erros);
    }

    public function test_nao_tenta_reconstruir_snapshot_ausente(): void
    {
        $this->assertSame(
            ['Snapshot fiscal ausente.'],
            app(AuditarSnapshotsFiscais::class)->validarSnapshot(null, 'factura', 7, 11)
        );
    }
}
