<?php

namespace Modules\Faturacao\Tests\Feature;

use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Empresa;
use Modules\Faturacao\Models\Cliente;
use Modules\Faturacao\Models\Produto;
use Modules\Faturacao\Services\FaturaService;
use Modules\Faturacao\Services\NotaCreditoDebitoService;
use Modules\Faturacao\Services\SafTExportService;
use Modules\Faturacao\Services\StockService;
use Tests\TestCase;

/** SAF-T: estrutura XSD em evolução com TaxTable, DocumentTotals e imposto/isenção por linha. */
class SafTEstruturaTest extends TestCase
{
    use RefreshDatabase;

    protected Empresa $empresa;

    protected Cliente $cliente;

    protected string $tmp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmp = sys_get_temp_dir().'/saft-'.uniqid();
        mkdir($this->tmp);
        $this->beforeApplicationDestroyed(function () {
            foreach (glob($this->tmp.'/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($this->tmp);
        });

        $recurso = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($recurso, $pem);
        file_put_contents($this->tmp.'/chave.pem', $pem);

        config([
            'faturacao.chave_privada_path' => $this->tmp.'/chave.pem',
            'faturacao.agt.ativo' => false,
            'faturacao.taxas_iva_permitidas' => [14.0, 0.0],
            'faturacao.agt.nd_codigo_nao_sujeicao' => 'M02',
            'faturacao.agt.nd_mencao_nao_sujeicao' => 'Não sujeito ao IVA',
            'faturacao.saft_source_id' => 'Teste',
            'faturacao.saft_product_id' => 'Saas1/Produtor de Testes',
            'faturacao.saft_product_company_tax_id' => '5001636863',
            'faturacao.saft_software_validation_number' => '0',
        ]);

        $this->empresa = Empresa::create([
            'nome_comercial' => 'Loja SAFT',
            'nif' => '5001636863',
            'numero_registo_comercial' => 'RC-5001636863',
            'morada' => 'Rua de Teste, 1',
            'municipio' => 'Luanda',
            'configuracoes' => ['faturacao' => [
                'saft_tax_entity' => '1',
                'saft_autofaturacao' => false,
                'saft_iva_caixa' => false,
                'saft_faturacao_terceiros' => false,
                'saft_retencao_iva_terceiros' => false,
            ]],
        ]);
        $this->cliente = Cliente::create([
            'empresa_id' => $this->empresa->id,
            'nome' => 'Cliente',
            'nif' => null,
            'pais' => 'AO',
            'morada' => 'Luanda',
            'morada_detalhe' => 'Rua de Teste, 2',
            'morada_cidade' => 'Luanda',
            'morada_provincia' => 'Luanda',
            'saft_self_billing_indicator' => false,
        ]);
    }

    protected function emitirDocumentos(): void
    {
        $criarProduto = function (string $codigo, string $nome, string $tipo = 'S'): Produto {
            return Produto::create([
                'empresa_id' => $this->empresa->id,
                'codigo' => $codigo,
                'nome' => $nome,
                'unidade' => 'UN',
                'preco_unitario' => '100.00',
                'taxa_iva' => '14',
                'ativo' => true,
                'controla_stock' => $tipo === 'P',
                'saft_product_type' => $tipo,
                'saft_product_number_code' => $codigo,
            ]);
        };

        $faturas = app(FaturaService::class);
        $servico = $criarProduto('SERV-001', 'Serviço');
        $livro = $criarProduto('LIV-001', 'Livro', 'P');
        app(StockService::class)->entrada($this->empresa, $livro, '10.000', 'Stock inicial de teste');
        $naoSujeito = $criarProduto('NS-001', 'Operação não sujeita');

        $faturas->emitir($faturas->criarRascunho($this->empresa, $this->cliente, [[
            'produto_id' => $servico->id,
            'descricao' => 'Serviço',
            'quantidade' => 1,
            'preco_unitario' => '1000.00',
            'taxa_iva' => 14,
            'tax_point_date' => now()->toDateString(),
        ]]));
        $faturas->emitir($faturas->criarRascunho($this->empresa, $this->cliente, [[
            'produto_id' => $livro->id,
            'descricao' => 'Livro',
            'quantidade' => 1,
            'preco_unitario' => '100.00',
            'taxa_iva' => 0,
            'motivo_isencao' => 'M13',
            'tax_point_date' => now()->toDateString(),
        ]]));
        $faturas->emitir($faturas->criarRascunho($this->empresa, $this->cliente, [[
            'produto_id' => $naoSujeito->id,
            'descricao' => 'Operação não sujeita',
            'quantidade' => 1,
            'preco_unitario' => '50.00',
            'taxa_iva' => 0,
            'motivo_isencao' => 'M02',
            'tax_point_date' => now()->toDateString(),
        ]]));

        $notas = app(NotaCreditoDebitoService::class);
        $produtoRepasse = $criarProduto('REP-001', 'Repasse de despesas');
        $notas->emitir($notas->criarRascunho($this->empresa->id, $this->cliente->id, 'debito', 'Repasse', [[
            'produto_id' => $produtoRepasse->id,
            'descricao' => 'Repasse de despesas',
            'quantidade' => 1,
            'preco_unitario' => '25.00',
            'taxa_iva' => 0,
            'tax_point_date' => now()->toDateString(),
        ]]));
    }

    protected function xml(): string
    {
        return app(SafTExportService::class)->gerar($this->empresa, now()->startOfYear(), now()->endOfYear());
    }

    protected function xpath(string $xml): DOMXPath
    {
        $dom = new DOMDocument;
        // Os testes estruturais usam XPath sem prefixos; o namespace é verificado separadamente.
        $dom->loadXML(preg_replace('/ xmlns="[^"]*"/', '', $xml, 1));

        return new DOMXPath($dom);
    }

    public function test_tem_taxtable_com_os_impostos_usados_e_documenttotals_em_cada_documento(): void
    {
        $this->emitirDocumentos();
        $xp = $this->xpath($this->xml());

        $entradas = collect($xp->query('//MasterFiles/TaxTable/TaxTableEntry'))
            ->map(fn ($e) => $xp->evaluate('string(TaxType)', $e).'/'.$xp->evaluate('string(TaxCode)', $e).'/'.$xp->evaluate('string(TaxPercentage)', $e))
            ->sort()->values()->all();

        $this->assertSame(['IVA/ISE/0.00', 'IVA/NOR/14.00', 'NS/NS/0.00'], $entradas);

        $this->assertSame('1.01_01', $xp->evaluate('string(/AuditFile/Header/AuditFileVersion)'));

        $this->assertSame(4, (int) $xp->evaluate('count(//Invoice/DocumentTotals)'));
        $this->assertSame(0, (int) $xp->evaluate('count(//Invoice/GrossTotal)'), 'Os totais já não ficam soltos na fatura.');
        $this->assertSame('1140.00', $xp->evaluate('string((//Invoice/DocumentTotals/GrossTotal)[1])'));
        $this->assertSame('140.00', $xp->evaluate('string((//Invoice/DocumentTotals/TaxPayable)[1])'));
    }

    public function test_linhas_isentas_nao_sujeitas_e_notas_de_debito_levam_o_codigo_de_isencao(): void
    {
        $this->emitirDocumentos();
        $xp = $this->xpath($this->xml());

        $this->assertSame('ISE', $xp->evaluate('string(//Invoice[Line/Description="Livro"]/Line/Tax/TaxCode)'));
        $this->assertSame('M13', $xp->evaluate('string(//Invoice[Line/Description="Livro"]/Line/TaxExemptionCode)'));

        $this->assertSame('NS', $xp->evaluate('string(//Invoice[Line/Description="Operação não sujeita"]/Line/Tax/TaxType)'));
        $this->assertSame('M02', $xp->evaluate('string(//Invoice[Line/Description="Operação não sujeita"]/Line/TaxExemptionCode)'));

        $this->assertSame('ND', $xp->evaluate('string(//Invoice[Line/Description="Repasse de despesas"]/InvoiceType)'));
        $this->assertSame('NS', $xp->evaluate('string(//Invoice[Line/Description="Repasse de despesas"]/Line/Tax/TaxType)'));
        $this->assertSame('0.00', $xp->evaluate('string(//Invoice[Line/Description="Repasse de despesas"]/DocumentTotals/TaxPayable)'));

        $this->assertSame('', $xp->evaluate('string(//Invoice[Line/Description="Serviço"]/Line/TaxExemptionCode)'));
    }

    public function test_o_ficheiro_leva_a_marca_de_estrutura_provisoria(): void
    {
        $this->assertStringContainsString('ESTRUTURA PROVISÓRIA', $this->xml());
    }
}
