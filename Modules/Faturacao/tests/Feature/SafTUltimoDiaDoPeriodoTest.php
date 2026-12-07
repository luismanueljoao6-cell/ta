<?php

namespace Modules\Faturacao\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Modules\Core\Models\Empresa;
use Modules\Core\Services\TenantManager;
use Modules\Faturacao\Models\Cliente;
use Modules\Faturacao\Models\Produto;
use Modules\Faturacao\Services\FaturaService;
use Modules\Faturacao\Services\SafTExportService;
use Modules\Faturacao\Services\SafTPreValidacao;
use Tests\TestCase;

/**
 * Os documentos do primeiro e do ÚLTIMO dia do período entram no SAF-T, seja
 * qual for a base de dados (em SQLite a data_emissao fica gravada com hora).
 */
class SafTUltimoDiaDoPeriodoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Emitir uma fatura exige chave privada de assinatura fiscal. No CI não
        // existe chave real, por isso geramos uma só para este processo de teste.
        $recurso = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($recurso, $chavePrivadaPem);

        $caminho = sys_get_temp_dir().'/faturacao-teste-'.uniqid().'.pem';
        file_put_contents($caminho, $chavePrivadaPem);

        config([
            'faturacao.chave_privada_path' => $caminho,
            'faturacao.saft_source_id' => 'Teste',
            'faturacao.saft_product_id' => 'Saas1/Produtor de Testes',
            'faturacao.saft_product_company_tax_id' => '4000000002',
            'faturacao.saft_software_validation_number' => '0',
        ]);

        $this->beforeApplicationDestroyed(function () use ($caminho) {
            @unlink($caminho);
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_documentos_do_primeiro_e_do_ultimo_dia_do_periodo_entram_no_saft(): void
    {
        $empresa = Empresa::create([
            'nome_comercial' => 'Empresa Ultimo Dia',
            'nif' => '4000000002',
            'numero_registo_comercial' => 'RC-4000000002',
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
        $cliente = Cliente::create([
            'empresa_id' => $empresa->id,
            'nome' => 'Cliente Ultimo Dia',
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
            'codigo' => 'SERV-ULTIMO-DIA',
            'nome' => 'Serviço',
            'unidade' => 'UN',
            'preco_unitario' => '5000.00',
            'taxa_iva' => '14',
            'ativo' => true,
            'controla_stock' => false,
            'saft_product_type' => 'S',
            'saft_product_number_code' => 'SERV-ULTIMO-DIA',
        ]);

        // A pré-validação verifica a assinatura com a chave pública arquivada
        // por empresa/versão; usa uma chave efémera de teste associada ao NIF.
        $diretorioChaves = sys_get_temp_dir().'/faturacao-chaves-'.uniqid();
        mkdir($diretorioChaves, 0700, true);
        file_put_contents(
            $diretorioChaves.'/'.$empresa->nif.'.pem',
            (string) file_get_contents(config('faturacao.chave_privada_path')),
        );
        config(['faturacao.chaves_dir' => $diretorioChaves]);
        $this->beforeApplicationDestroyed(function () use ($diretorioChaves) {
            foreach (glob($diretorioChaves.'/*') ?: [] as $ficheiro) {
                @unlink($ficheiro);
            }

            @rmdir($diretorioChaves);
        });

        $faturas = app(FaturaService::class);

        foreach (['2026-11-01 08:00:00', '2026-11-30 22:30:00'] as $momento) {
            Carbon::setTestNow($momento);

            $faturas->emitir(
                $faturas->criarRascunho($empresa, $cliente, [
                    ['produto_id' => $produto->id, 'descricao' => 'Serviço', 'quantidade' => 1, 'preco_unitario' => 5000, 'taxa_iva' => 14, 'tax_point_date' => Carbon::now()->toDateString()],
                ])
            );
        }

        // O SAF-T gera-se depois de o período fechar.
        Carbon::setTestNow('2026-12-05 10:00:00');

        $xml = app(TenantManager::class)->semTenant(fn () => app(SafTExportService::class)->gerar(
            $empresa,
            Carbon::parse('2026-11-01'),
            Carbon::parse('2026-11-30'),
        ));

        $this->assertStringContainsString('<NumberOfEntries>2</NumberOfEntries>', $xml);

        // A regressão original estava na pré-validação: este assert falha com
        // whereBetween no SQLite quando a data do último dia contém hora.
        $erros = app(TenantManager::class)->semTenant(fn () => app(SafTPreValidacao::class)->validar(
            $empresa,
            Carbon::parse('2026-11-01'),
            Carbon::parse('2026-11-30'),
        ));

        $this->assertSame([], $erros);
    }
}
