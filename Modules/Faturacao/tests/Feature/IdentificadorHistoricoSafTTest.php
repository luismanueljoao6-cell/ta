<?php

namespace Modules\Faturacao\Tests\Feature;

use Modules\Faturacao\Support\IdentificadorHistoricoSafT;
use Tests\TestCase;

class IdentificadorHistoricoSafTTest extends TestCase
{
    public function test_customer_id_e_deterministico_e_respeita_o_limite_xsd(): void
    {
        $adquirente = [
            'cliente_id' => 25,
            'nome' => 'Cliente Histórico',
            'nif' => '500000001',
            'pais' => 'AO',
            'morada' => 'Luanda',
            'saft_account_id' => null,
            'morada_detalhe' => 'Rua 1',
            'morada_cidade' => 'Luanda',
            'morada_codigo_postal' => null,
            'morada_provincia' => 'Luanda',
            'telefone' => null,
            'email' => null,
            'saft_self_billing_indicator' => false,
        ];

        $id = IdentificadorHistoricoSafT::customerId(7, $adquirente);

        $this->assertSame($id, IdentificadorHistoricoSafT::customerId(7, $adquirente));
        $this->assertSame(30, strlen($id));
        $this->assertStringStartsWith('C', $id);
    }

    public function test_customer_id_isola_empresas_e_versoes_fiscais_distintas(): void
    {
        $adquirente = [
            'cliente_id' => 25,
            'nome' => 'Cliente Histórico',
            'nif' => '500000001',
            'pais' => 'AO',
            'morada' => 'Luanda',
            'saft_account_id' => null,
            'morada_detalhe' => 'Rua 1',
            'morada_cidade' => 'Luanda',
            'morada_codigo_postal' => null,
            'morada_provincia' => 'Luanda',
            'telefone' => null,
            'email' => null,
            'saft_self_billing_indicator' => false,
        ];

        $original = IdentificadorHistoricoSafT::customerId(7, $adquirente);
        $outraEmpresa = IdentificadorHistoricoSafT::customerId(8, $adquirente);
        $outroRetrato = IdentificadorHistoricoSafT::customerId(7, [...$adquirente, 'nome' => 'Nome alterado']);

        $this->assertNotSame($original, $outraEmpresa);
        $this->assertNotSame($original, $outroRetrato);
    }

    public function test_product_code_e_deterministico_e_respeita_o_limite_xsd(): void
    {
        $produto = [
            'id' => 91,
            'codigo' => 'ART-001',
            'descricao' => 'Artigo',
            'unidade' => 'UN',
            'saft_product_type' => 'P',
            'saft_product_number_code' => 'GTIN-ART-001',
        ];

        $id = IdentificadorHistoricoSafT::productCode(7, $produto);

        $this->assertNotNull($id);
        $this->assertSame($id, IdentificadorHistoricoSafT::productCode(7, $produto));
        $this->assertSame(60, strlen($id));
        $this->assertStringStartsWith('P', $id);
        $this->assertNotSame($id, IdentificadorHistoricoSafT::productCode(8, $produto));
        $this->assertNotSame($id, IdentificadorHistoricoSafT::productCode(7, [...$produto, 'descricao' => 'Descrição alterada']));
    }

    public function test_customer_id_normaliza_unicode_em_nfc(): void
    {
        $composto = [
            'cliente_id' => 25,
            'nome' => 'Café Histórico',
            'nif' => '500000001',
            'pais' => 'AO',
            'morada' => 'Luanda',
            'saft_account_id' => null,
            'morada_detalhe' => 'Rua 1',
            'morada_cidade' => 'Luanda',
            'morada_codigo_postal' => null,
            'morada_provincia' => 'Luanda',
            'telefone' => null,
            'email' => null,
            'saft_self_billing_indicator' => false,
        ];
        $decomposto = [...$composto, 'nome' => "Cafe\u{0301} Histórico"];

        $this->assertSame(
            IdentificadorHistoricoSafT::customerId(7, $composto),
            IdentificadorHistoricoSafT::customerId(7, $decomposto),
        );
    }


    public function test_product_code_changes_when_product_type_or_number_code_changes(): void
    {
        $produto = [
            'id' => 91,
            'codigo' => 'ART-001',
            'descricao' => 'Artigo',
            'unidade' => 'UN',
            'saft_product_type' => 'P',
            'saft_product_number_code' => 'GTIN-ART-001',
        ];

        $original = IdentificadorHistoricoSafT::productCode(7, $produto);

        $this->assertNotSame($original, IdentificadorHistoricoSafT::productCode(7, [...$produto, 'saft_product_type' => 'S']));
        $this->assertNotSame($original, IdentificadorHistoricoSafT::productCode(7, [...$produto, 'saft_product_number_code' => 'GTIN-ART-002']));
    }

    public function test_linha_sem_produto_nao_recebe_product_code_ficticio(): void
    {
        $this->assertNull(IdentificadorHistoricoSafT::productCode(7, [
            'id' => null,
            'codigo' => null,
            'descricao' => 'Serviço livre',
            'unidade' => null,
        ]));
    }
}
