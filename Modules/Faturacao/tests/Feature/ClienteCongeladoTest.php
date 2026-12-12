<?php

namespace Modules\Faturacao\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Empresa;
use Modules\Faturacao\Models\Cliente;
use Modules\Faturacao\Models\Fatura;
use Modules\Faturacao\Models\Produto;
use Modules\Faturacao\Services\AssinaturaFiscalService;
use Modules\Faturacao\Services\FaturaService;
use Modules\Faturacao\Services\NotaCreditoDebitoService;
use Modules\Faturacao\Services\ReciboService;
use Modules\Faturacao\Support\Jws;
use Modules\Faturacao\Support\QrCodeAgt;
use Tests\TestCase;

class ClienteCongeladoTest extends TestCase
{
    use RefreshDatabase;

    protected string $publica;

    protected function setUp(): void
    {
        parent::setUp();

        $recurso = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($recurso, $privadaPem);

        $privada = sys_get_temp_dir().'/congelado-priv-'.uniqid().'.pem';
        $this->publica = sys_get_temp_dir().'/congelado-pub-'.uniqid().'.pem';
        file_put_contents($privada, $privadaPem);
        file_put_contents($this->publica, openssl_pkey_get_details($recurso)['key']);

        config([
            'faturacao.chave_privada_path' => $privada,
            'faturacao.chaves_dir' => sys_get_temp_dir().'/congelado-sem-chaves-'.uniqid(),
            'faturacao.saft_source_id' => 'Teste',
            'faturacao.saft_product_id' => 'Saas1/Produtor de Testes',
            'faturacao.saft_product_company_tax_id' => '500000001',
            'faturacao.saft_software_validation_number' => '0',
        ]);

        $this->beforeApplicationDestroyed(function () use ($privada) {
            @unlink($privada);
            @unlink($this->publica);
        });
    }

    protected function emitir(string $nif, ?string $nifCliente = null): array
    {
        $empresa = Empresa::create([
            'nome_comercial' => 'Loja '.$nif,
            'nif' => $nif,
            'numero_registo_comercial' => 'RC-'.$nif,
            'configuracoes' => ['faturacao' => [
                'saft_tax_entity' => '1',
                'saft_autofaturacao' => false,
                'saft_iva_caixa' => false,
                'saft_faturacao_terceiros' => false,
                'saft_retencao_iva_terceiros' => false,
            ]],
        ]);
        $cliente = Cliente::create([
            'empresa_id' => $empresa->id,
            'nome' => 'Cliente Original',
            'nif' => $nifCliente,
            'pais' => 'AO',
            'morada' => 'Luanda',
            'morada_detalhe' => 'Rua de Teste, 1',
            'morada_cidade' => 'Luanda',
            'morada_provincia' => 'Luanda',
            'saft_self_billing_indicator' => false,
        ]);
        $produto = Produto::create([
            'empresa_id' => $empresa->id,
            'codigo' => 'SERV-'.$nif,
            'nome' => 'Serviço',
            'unidade' => 'UN',
            'preco_unitario' => '1000.00',
            'taxa_iva' => '14',
            'ativo' => true,
            'controla_stock' => false,
            'saft_product_type' => 'S',
            'saft_product_number_code' => 'SERV-'.$nif,
        ]);

        $servico = app(FaturaService::class);
        $linhas = [[
            'produto_id' => $produto->id,
            'descricao' => 'Serviço',
            'quantidade' => 1,
            'preco_unitario' => 1000,
            'taxa_iva' => 14,
            'tax_point_date' => '2026-12-07',
        ]];

        return [$empresa, $cliente, $servico->emitir($servico->criarRascunho($empresa, $cliente, $linhas))];
    }

    public function test_emissao_congela_nif_nome_e_pais_do_cliente(): void
    {
        [, , $fatura] = $this->emitir('330000001', '987654321');

        $this->assertSame('Cliente Original', $fatura->cliente_nome);
        $this->assertSame('987654321', $fatura->cliente_nif);
        $this->assertSame('AO', $fatura->cliente_pais);
        $this->assertSame(30, strlen($fatura->snapshot_fiscal['identificadores_saft']['customer_id']));
        $this->assertSame('sha256-v2', $fatura->snapshot_fiscal['identificadores_saft']['algoritmo']);
    }

    public function test_editar_o_cliente_depois_nao_altera_o_que_foi_assinado(): void
    {
        [, $cliente, $fatura] = $this->emitir('330000002', '987654321');
        $original = Jws::payload($fatura->hash);
        $customerIdHistorico = $fatura->snapshot_fiscal['identificadores_saft']['customer_id'];

        Cliente::withoutGlobalScopes()->whereKey($cliente->id)->update(['nome' => 'Nome Alterado Lda', 'nif' => '111111111']);
        $fatura = Fatura::withoutGlobalScopes()->findOrFail($fatura->id);

        $this->assertSame($original, $fatura->construirStringParaAssinar());
        $this->assertTrue(app(AssinaturaFiscalService::class)->verificar($fatura->construirStringParaAssinar(), $fatura->hash, $this->publica));

        $assinado = json_decode((string) $original, true);
        $this->assertSame('Cliente Original', $assinado['companyName']);
        $this->assertSame('987654321', $assinado['customerTaxID']);
        $this->assertSame($customerIdHistorico, $fatura->snapshot_fiscal['identificadores_saft']['customer_id']);
    }

    public function test_recibo_tambem_congela_o_cliente(): void
    {
        [$empresa, $cliente, $fatura] = $this->emitir('330000003');

        $recibo = app(ReciboService::class)->emitir($empresa->id, $cliente->id, '500.00', 'dinheiro', $fatura->id);

        $this->assertSame('Cliente Original', $recibo->cliente_nome);
        $this->assertSame('AO', $recibo->cliente_pais);
        $this->assertSame(30, strlen($recibo->snapshot_fiscal['identificadores_saft']['customer_id']));
    }

    public function test_recibo_associado_reutiliza_identidade_historica_da_fatura(): void
    {
        [$empresa, $cliente, $fatura] = $this->emitir('330000007', '987654321');
        $snapshotOriginal = $fatura->snapshot_fiscal;

        Cliente::withoutGlobalScopes()->whereKey($cliente->id)->update([
            'nome' => 'Nome alterado antes do recibo',
            'nif' => '111111111',
            'morada' => 'Morada nova',
        ]);

        $recibo = app(ReciboService::class)->emitir($empresa->id, $cliente->id, '500.00', 'dinheiro', $fatura->id);

        $this->assertSame($snapshotOriginal['adquirente'], $recibo->snapshot_fiscal['adquirente']);
        $this->assertSame(
            $snapshotOriginal['identificadores_saft']['customer_id'],
            $recibo->snapshot_fiscal['identificadores_saft']['customer_id'],
        );
    }

    public function test_nota_de_credito_reutiliza_identidade_historica_da_fatura(): void
    {
        [$empresa, $cliente, $fatura] = $this->emitir('330000006', '987654321');
        $snapshotOriginal = $fatura->snapshot_fiscal;

        Cliente::withoutGlobalScopes()->whereKey($cliente->id)->update([
            'nome' => 'Nome alterado depois da factura',
            'nif' => '111111111',
            'morada' => 'Morada nova',
        ]);

        $servico = app(NotaCreditoDebitoService::class);
        $nota = $servico->emitir($servico->criarParaAnularFatura($fatura, 'Anulação de teste'));

        $this->assertSame($snapshotOriginal['adquirente'], $nota->snapshot_fiscal['adquirente']);
        $this->assertSame(
            $snapshotOriginal['identificadores_saft']['customer_id'],
            $nota->snapshot_fiscal['identificadores_saft']['customer_id'],
        );
    }

    public function test_emissao_congela_product_code_e_nota_de_credito_reutiliza_snapshot(): void
    {
        $empresa = Empresa::create([
            'nome_comercial' => 'Loja 330000008',
            'nif' => '330000008',
            'numero_registo_comercial' => 'RC-330000008',
            'configuracoes' => ['faturacao' => [
                'saft_tax_entity' => '1',
                'saft_autofaturacao' => false,
                'saft_iva_caixa' => false,
                'saft_faturacao_terceiros' => false,
                'saft_retencao_iva_terceiros' => false,
            ]],
        ]);
        $cliente = Cliente::create([
            'empresa_id' => $empresa->id,
            'nome' => 'Cliente de produto',
            'nif' => '987654321',
            'pais' => 'AO',
            'morada' => 'Luanda',
            'morada_detalhe' => 'Rua de Teste, 1',
            'morada_cidade' => 'Luanda',
            'morada_provincia' => 'Luanda',
            'saft_self_billing_indicator' => false,
        ]);
        $produto = Produto::create([
            'empresa_id' => $empresa->id,
            'codigo' => 'ARTIGO-ORIGINAL',
            'nome' => 'Descrição original',
            'unidade' => 'UN',
            'preco_unitario' => '100.00',
            'taxa_iva' => '14',
            'ativo' => true,
            'controla_stock' => false,
            'saft_product_type' => 'P',
            'saft_product_number_code' => 'GTIN-ARTIGO-ORIGINAL',
        ]);

        $servico = app(FaturaService::class);
        $fatura = $servico->emitir($servico->criarRascunho($empresa, $cliente, [
            [
                'produto_id' => $produto->id,
                'descricao' => 'Descrição original',
                'quantidade' => 1,
                'preco_unitario' => 100,
                'taxa_iva' => 14,
                'tax_point_date' => '2026-12-07',
            ],
        ]));

        $snapshotOriginal = $fatura->snapshot_fiscal;
        $productCode = $snapshotOriginal['linhas'][0]['produto']['identificadores_saft']['product_code'];

        $this->assertSame(60, strlen($productCode));
        $this->assertSame('sha256-v2', $snapshotOriginal['linhas'][0]['produto']['identificadores_saft']['algoritmo']);
        $this->assertCount(1, $snapshotOriginal['linhas']);

        Produto::withoutGlobalScopes()->whereKey($produto->id)->update([
            'codigo' => 'ARTIGO-ALTERADO',
            'nome' => 'Descrição alterada',
            'unidade' => 'CX',
        ]);

        $fatura = Fatura::withoutGlobalScopes()->findOrFail($fatura->id);
        $this->assertSame($snapshotOriginal, $fatura->snapshot_fiscal);

        $notas = app(NotaCreditoDebitoService::class);
        $nota = $notas->emitir($notas->criarParaAnularFatura($fatura, 'Anulação de teste'));

        $this->assertSame(
            $productCode,
            $nota->snapshot_fiscal['linhas'][0]['produto']['identificadores_saft']['product_code'],
        );
    }

    public function test_url_do_qr_vem_do_documento_assinado(): void
    {
        [, , $fatura] = $this->emitir('330000004');

        $this->assertSame(QrCodeAgt::url('330000004', $fatura->numero_documento), $fatura->urlQrAgt());
    }

    public function test_rascunho_nao_tem_url_de_qr(): void
    {
        $empresa = Empresa::create(['nome_comercial' => 'Loja', 'nif' => '330000005']);
        $cliente = Cliente::create(['empresa_id' => $empresa->id, 'nome' => 'Cliente Original']);
        $servico = app(FaturaService::class);
        $rascunho = $servico->criarRascunho($empresa, $cliente, [['descricao' => 'Serviço', 'quantidade' => 1, 'preco_unitario' => 1000, 'taxa_iva' => 14, 'tax_point_date' => now()->toDateString()]]);

        $this->assertNull($rascunho->urlQrAgt());
    }
}
