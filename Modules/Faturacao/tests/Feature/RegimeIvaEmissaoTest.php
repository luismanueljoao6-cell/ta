<?php

namespace Modules\Faturacao\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Empresa;
use Modules\Faturacao\Models\Cliente;
use Modules\Faturacao\Services\FaturaService;
use Tests\TestCase;

class RegimeIvaEmissaoTest extends TestCase
{
    use RefreshDatabase;

    protected Empresa $empresa;

    protected Cliente $cliente;

    protected function setUp(): void
    {
        parent::setUp();

        $chave = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($chave, $pem);
        $caminho = sys_get_temp_dir().'/regime-iva-'.uniqid().'.pem';
        file_put_contents($caminho, $pem);
        $this->beforeApplicationDestroyed(fn () => @unlink($caminho));

        config([
            'faturacao.chave_privada_path' => $caminho,
            'faturacao.agt.ativo' => false,
            'faturacao.taxas_iva_permitidas' => [14.0],
        ]);

        $this->empresa = Empresa::create([
            'nome_comercial' => 'Empresa de teste',
            'nif' => '5001636863',
        ]);
        $this->cliente = Cliente::create([
            'empresa_id' => $this->empresa->id,
            'nome' => 'Cliente de teste',
        ]);
    }

    public function test_nao_emite_documentos_com_regimes_simplificado_ou_exclusao(): void
    {
        $faturas = app(FaturaService::class);

        foreach ([
            'simplificado' => 'Regime Simplificado não liquida IVA nas linhas das facturas',
            'exclusao' => 'Regime de Exclusão exige menção e tratamento fiscal próprios',
            'transitorio' => 'Regime Transitório exige enquadramento e tratamento fiscal próprios',
        ] as $regime => $mensagem) {
            $this->empresa->forceFill([
                'configuracoes' => ['faturacao' => ['regime_iva' => $regime]],
            ])->save();

            $fatura = $faturas->criarRascunho($this->empresa, $this->cliente, [
                ['descricao' => 'Serviço', 'quantidade' => 1, 'preco_unitario' => '100.00', 'taxa_iva' => 14, 'tax_point_date' => now()->toDateString()],
            ]);

            try {
                $faturas->emitir($fatura);
                $this->fail("A emissão não devia ser permitida no regime {$regime}.");
            } catch (\DomainException $exception) {
                $this->assertStringContainsString($mensagem, $exception->getMessage());
            }

            $fatura->refresh();
            $this->assertSame('rascunho', $fatura->estado);
            $this->assertNull($fatura->numero_documento);
            $this->assertNull($fatura->hash);
        }
    }
}
