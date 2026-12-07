<?php

namespace Modules\Faturacao\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Models\Empresa;
use Modules\Core\Services\TenantManager;
use Modules\Faturacao\Jobs\GerarSafTJob;
use Modules\Faturacao\Services\SafTExportService;
use Modules\Faturacao\Services\SafTValidadorXsd;
use Tests\TestCase;

class GerarSafTJobTest extends TestCase
{
    use RefreshDatabase;

    protected string $inicio;

    protected string $fim;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->inicio = now()->startOfMonth()->toDateString();
        $this->fim = now()->toDateString();
        config([
            'faturacao.saft_source_id' => 'Teste',
            'faturacao.saft_product_id' => 'Saas1/Produtor de Testes',
            'faturacao.saft_product_company_tax_id' => '6200000001',
            'faturacao.saft_software_validation_number' => '0',
        ]);
    }

    protected function xsd(string $elementoRaiz, string $tipo): string
    {
        $caminho = sys_get_temp_dir().'/saft-job-'.uniqid().'.xsd';
        file_put_contents($caminho, '<?xml version="1.0"?>'
            .'<xs:schema xmlns:xs="http://www.w3.org/2001/XMLSchema">'
            .'<xs:element name="'.$elementoRaiz.'" type="'.$tipo.'"/>'
            .'</xs:schema>');
        $this->beforeApplicationDestroyed(fn () => @unlink($caminho));

        return $caminho;
    }

    protected function empresa(): Empresa
    {
        return Empresa::create([
            'nome_comercial' => 'Empresa SAF-T Job',
            'nif' => '6200000001',
            'numero_registo_comercial' => 'RC-6200000001',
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
    }

    protected function executar(Empresa $empresa): void
    {
        app(TenantManager::class)->semTenant(function () use ($empresa) {
            (new GerarSafTJob($empresa, $this->inicio, $this->fim))
                ->handle(app(SafTExportService::class), app(SafTValidadorXsd::class));
        });
    }

    protected function principal(Empresa $empresa): string
    {
        return "faturacao/saft/{$empresa->id}/SAFT_{$this->inicio}_{$this->fim}.xml";
    }

    public function test_sem_xsd_nao_publica_nem_disponibiliza_o_xml(): void
    {
        config(['faturacao.saft_xsd_path' => sys_get_temp_dir().'/nao-existe-'.uniqid().'.xsd']);
        $empresa = $this->empresa();

        try {
            $this->executar($empresa);
            $this->fail('O job devia falhar sem o XSD oficial.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('não foi validado pelo XSD oficial', $e->getMessage());
        }

        Storage::disk('local')->assertMissing($this->principal($empresa));
        $diagnosticos = Storage::disk('local')->files("faturacao/saft/{$empresa->id}/rejeitados");
        $this->assertNotEmpty($diagnosticos);
        $meta = collect($diagnosticos)
            ->first(fn (string $ficheiro) => str_ends_with($ficheiro, '.json'));
        $this->assertNotNull($meta);
        $dados = json_decode(Storage::disk('local')->get($meta), true);
        $this->assertSame(GerarSafTJob::ESTADO_SEM_VALIDACAO, $dados['estado']);
    }

    public function test_xsd_diferente_da_referencia_adoptada_nao_publica(): void
    {
        config(['faturacao.saft_xsd_path' => $this->xsd('AuditFile', 'xs:anyType')]);
        $empresa = $this->empresa();

        try {
            $this->executar($empresa);
            $this->fail('O job devia recusar um XSD diferente da referência 1.01_01 adoptada.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('não corresponde à referência 1.01_01', $e->getMessage());
        }

        Storage::disk('local')->assertMissing($this->principal($empresa));
        $this->assertNotEmpty(Storage::disk('local')->files("faturacao/saft/{$empresa->id}/rejeitados"));
    }

    public function test_xml_que_nao_cumpre_o_xsd_nao_e_publicado(): void
    {
        config(['faturacao.saft_xsd_path' => $this->xsd('Outro', 'xs:string')]);
        $empresa = $this->empresa();

        try {
            $this->executar($empresa);
            $this->fail('O job devia falhar com um XML não conforme ao XSD.');
        } catch (\RuntimeException) {
            // esperado
        }

        Storage::disk('local')->assertMissing($this->principal($empresa));
        $this->assertNotEmpty(Storage::disk('local')->files("faturacao/saft/{$empresa->id}/rejeitados"));
    }

    public function test_em_producao_xsd_diferente_da_referencia_nao_publica(): void
    {
        $this->app['env'] = 'production';
        config([
            'faturacao.saft_software_validation_number' => '123/AGT/2026',
            'faturacao.saft_xsd_path' => $this->xsd('AuditFile', 'xs:anyType'),
        ]);
        $empresa = $this->empresa();

        try {
            $this->executar($empresa);
            $this->fail('O job devia recusar um XSD que não corresponde à referência 1.01_01.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('XSD 1.01_01', $e->getMessage());
        }

        Storage::disk('local')->assertMissing($this->principal($empresa));
    }

    public function test_em_producao_sem_xsd_nao_publica(): void
    {
        $this->app['env'] = 'production';
        config([
            'faturacao.saft_software_validation_number' => '123/AGT/2026',
            'faturacao.saft_xsd_path' => sys_get_temp_dir().'/nao-existe-'.uniqid().'.xsd',
        ]);
        $empresa = $this->empresa();

        try {
            $this->executar($empresa);
            $this->fail('O job devia falhar em produção sem o XSD oficial.');
        } catch (\RuntimeException) {
            // esperado
        }

        Storage::disk('local')->assertMissing($this->principal($empresa));
    }
}
