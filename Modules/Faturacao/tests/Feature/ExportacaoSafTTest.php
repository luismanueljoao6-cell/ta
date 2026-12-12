<?php

namespace Modules\Faturacao\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Empresa;
use Modules\Core\Services\TenantManager;
use Modules\Faturacao\Models\Cliente;
use Modules\Faturacao\Models\Produto;
use Modules\Faturacao\Services\FaturaService;
use Modules\Faturacao\Services\NotaCreditoDebitoService;
use Modules\Faturacao\Services\SafTExportService;
use Tests\TestCase;

class ExportacaoSafTTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Emitir uma fatura exige chave privada de assinatura fiscal. No CI
        // não existe chave real, por isso geramos uma só para este processo
        // de teste — nunca escrita de forma persistente, nunca reutilizada.
        $recurso = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($recurso, $chavePrivadaPem);

        $caminho = sys_get_temp_dir().'/faturacao-teste-'.uniqid().'.pem';
        file_put_contents($caminho, $chavePrivadaPem);

        config([
            'faturacao.chave_privada_path' => $caminho,
            'faturacao.saft_source_id' => 'Teste',
            'faturacao.saft_product_id' => 'Saas1/Produtor de Testes',
            'faturacao.saft_product_company_tax_id' => '4000000001',
            'faturacao.saft_software_validation_number' => '0',
        ]);

        $this->beforeApplicationDestroyed(function () use ($caminho) {
            @unlink($caminho);
        });
    }

    /**
     * Reproduz exatamente o bug real: um worker de filas não tem tenant
     * "ambiente" nenhum. Sem o bypass no GerarSafTJob, esta chamada
     * devolveria um XML sem clientes nem faturas — mesmo com dados na
     * base de dados — porque a TenantScope (fail-closed) bloquearia as
     * queries de Cliente/Produto/Fatura por trás do
     * SafTExportService::gerar().
     */
    public function test_saft_inclui_dados_mesmo_sem_tenant_ambiente_definido(): void
    {
        $empresa = Empresa::create([
            'nome_comercial' => 'Empresa SAF-T',
            'nif' => '4000000001',
            'numero_registo_comercial' => 'RC-4000000001',
            'morada' => 'Rua de Teste, 1',
            'municipio' => 'Luanda',
            'configuracoes' => ['faturacao' => ['saft_tax_entity' => '1', 'saft_autofaturacao' => false, 'saft_iva_caixa' => false, 'saft_faturacao_terceiros' => false, 'saft_retencao_iva_terceiros' => false]],
        ]);
        $cliente = Cliente::create([
            'empresa_id' => $empresa->id,
            'nome' => 'Cliente SAF-T',
            'nif' => null,
            'pais' => 'AO',
            'morada' => 'Luanda',
            'morada_detalhe' => 'Rua de Teste, 2',
            'morada_cidade' => 'Luanda',
            'morada_provincia' => 'Luanda',
            'saft_self_billing_indicator' => false,
        ]);
        $produto = Produto::create([
            'empresa_id' => $empresa->id,
            'codigo' => 'SERV-001',
            'nome' => 'Serviço',
            'unidade' => 'UN',
            'preco_unitario' => '5000.00',
            'taxa_iva' => '14',
            'ativo' => true,
            'controla_stock' => false,
            'saft_product_type' => 'S',
            'saft_product_number_code' => 'SERV-001',
        ]);

        app(FaturaService::class)->emitir(
            app(FaturaService::class)->criarRascunho($empresa, $cliente, [[
                'produto_id' => $produto->id,
                'descricao' => 'Serviço',
                'quantidade' => 1,
                'preco_unitario' => 5000,
                'taxa_iva' => 14,
                'tax_point_date' => now()->toDateString(),
            ]])
        );

        // Confirma que NÃO há tenant definido neste teste (tal como num
        // worker de filas real) antes de gerar o XML.
        $this->assertFalse(app(TenantManager::class)->has());

        $xml = app(TenantManager::class)->semTenant(fn () => app(SafTExportService::class)->gerar(
            $empresa,
            now()->startOfMonth(),
            now()->endOfMonth(),
        ));

        $this->assertStringContainsString('Cliente SAF-T', $xml);
        $this->assertStringContainsString('<NumberOfEntries>1</NumberOfEntries>', $xml);
        $this->assertStringContainsString($empresa->nif, $xml);
    }

    public function test_snapshot_fiscal_preserva_adquirente_e_produto_apos_alteracao_do_cadastro(): void
    {
        $empresa = Empresa::create([
            'nome_comercial' => 'Empresa Snapshot',
            'nif' => '4000000002',
            'numero_registo_comercial' => 'RC-4000000002',
            'morada' => 'Rua de Teste, 1',
            'municipio' => 'Luanda',
            'configuracoes' => ['faturacao' => ['saft_tax_entity' => '1', 'saft_autofaturacao' => false, 'saft_iva_caixa' => false, 'saft_faturacao_terceiros' => false, 'saft_retencao_iva_terceiros' => false]],
        ]);
        $cliente = Cliente::create([
            'empresa_id' => $empresa->id,
            'nome' => 'Adquirente Original',
            'nif' => '500000001',
            'pais' => 'AO',
            'morada' => 'Rua Original',
            'morada_detalhe' => 'Rua Original, 1',
            'morada_cidade' => 'Luanda',
            'saft_self_billing_indicator' => false,
        ]);
        $produto = Produto::create([
            'empresa_id' => $empresa->id,
            'codigo' => 'SKU-ORIGINAL',
            'nome' => 'Produto Original',
            'unidade' => 'kg',
            'preco_unitario' => '12.50',
            'taxa_iva' => 14,
            'saft_product_type' => 'P',
            'saft_product_number_code' => 'SKU-ORIGINAL',
        ]);

        $faturas = app(FaturaService::class);
        $fatura = $faturas->emitir($faturas->criarRascunho($empresa, $cliente, [
            [
                'produto_id' => $produto->id,
                'descricao' => 'Linha fiscal original',
                'quantidade' => '2.000',
                'preco_unitario' => '12.50',
                'taxa_iva' => 14,
                'tax_point_date' => now()->toDateString(),
            ],
        ]));

        $snapshot = $fatura->fresh()->snapshot_fiscal;
        $this->assertSame('Adquirente Original', $snapshot['adquirente']['nome']);
        $this->assertSame('500000001', $snapshot['adquirente']['nif']);
        $this->assertSame('Rua Original', $snapshot['adquirente']['morada']);
        $this->assertSame('SKU-ORIGINAL', $snapshot['linhas'][0]['produto']['codigo']);
        $this->assertSame('Produto Original', $snapshot['linhas'][0]['produto']['descricao']);
        $this->assertSame('kg', $snapshot['linhas'][0]['produto']['unidade']);

        $cliente->update(['nome' => 'Adquirente Alterado', 'nif' => '500000099', 'morada' => 'Rua Nova']);
        $produto->update(['codigo' => 'SKU-NOVO', 'nome' => 'Produto Alterado', 'unidade' => 'un']);

        $snapshotDepois = $fatura->fresh()->snapshot_fiscal;
        $this->assertSame('Adquirente Original', $snapshotDepois['adquirente']['nome']);
        $this->assertSame('500000001', $snapshotDepois['adquirente']['nif']);
        $this->assertSame('Rua Original', $snapshotDepois['adquirente']['morada']);
        $this->assertSame('SKU-ORIGINAL', $snapshotDepois['linhas'][0]['produto']['codigo']);
        $this->assertSame('Produto Original', $snapshotDepois['linhas'][0]['produto']['descricao']);
        $this->assertSame('kg', $snapshotDepois['linhas'][0]['produto']['unidade']);
    }

    public function test_snapshot_da_nota_de_credito_preserva_tipo_de_correcao_e_produto_da_origem(): void
    {
        $empresa = Empresa::create([
            'nome_comercial' => 'Empresa Nota Snapshot',
            'nif' => '4000000003',
            'numero_registo_comercial' => 'RC-4000000003',
            'morada' => 'Rua de Teste, 1',
            'municipio' => 'Luanda',
            'configuracoes' => ['faturacao' => ['saft_tax_entity' => '1', 'saft_autofaturacao' => false, 'saft_iva_caixa' => false, 'saft_faturacao_terceiros' => false, 'saft_retencao_iva_terceiros' => false]],
        ]);
        $cliente = Cliente::create([
            'empresa_id' => $empresa->id,
            'nome' => 'Adquirente Nota',
            'nif' => '500000003',
            'pais' => 'AO',
            'morada' => 'Rua da Nota',
            'morada_detalhe' => 'Rua da Nota, 1',
            'morada_cidade' => 'Luanda',
            'saft_self_billing_indicator' => false,
        ]);
        $produto = Produto::create([
            'empresa_id' => $empresa->id,
            'codigo' => 'SKU-NOTA',
            'nome' => 'Produto da Nota',
            'unidade' => 'un',
            'preco_unitario' => '12.50',
            'taxa_iva' => 14,
            'saft_product_type' => 'P',
            'saft_product_number_code' => 'SKU-NOTA',
        ]);

        $faturas = app(FaturaService::class);
        $fatura = $faturas->emitir($faturas->criarRascunho($empresa, $cliente, [[
            'produto_id' => $produto->id,
            'descricao' => 'Linha original',
            'quantidade' => '2',
            'preco_unitario' => '12.50',
            'taxa_iva' => 14,
            'tax_point_date' => now()->toDateString(),
        ]]));

        $linhaOriginal = $fatura->linhas()->firstOrFail();
        $notas = app(NotaCreditoDebitoService::class);
        $nota = $notas->emitir($notas->criarRascunho(
            $empresa->id,
            $cliente->id,
            'credito',
            'Rectificação parcial',
            [[
                'fatura_linha_id' => $linhaOriginal->id,
                'tipo_ajuste' => 'quantidade',
                'descricao' => 'Descrição enviada pelo formulário',
                'quantidade' => '1',
                'preco_unitario' => '12.50',
                'taxa_iva' => 14,
                'tax_point_date' => now()->toDateString(),
            ]],
            $fatura->id,
        ));

        $snapshot = $nota->fresh()->snapshot_fiscal;

        $this->assertSame('rectificacao', $snapshot['tipo_correcao']);
        $this->assertSame('SKU-NOTA', $snapshot['linhas'][0]['produto']['codigo']);
        $this->assertSame('Produto da Nota', $snapshot['linhas'][0]['produto']['descricao']);
        $this->assertSame('un', $snapshot['linhas'][0]['produto']['unidade']);
        $this->assertNotEmpty($snapshot['documento_origem']);
        $this->assertSame('SKU-NOTA', $snapshot['documento_origem']['linhas'][0]['produto']['codigo']);
    }
}
