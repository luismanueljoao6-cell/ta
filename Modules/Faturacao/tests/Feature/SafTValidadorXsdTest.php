<?php

namespace Modules\Faturacao\Tests\Feature;

use Modules\Faturacao\Services\SafTValidadorXsd;
use Tests\TestCase;

class SafTValidadorXsdTest extends TestCase
{
    protected function xsd(string $elementoRaiz, string $tipo): string
    {
        $caminho = sys_get_temp_dir().'/saft-teste-'.uniqid().'.xsd';
        file_put_contents($caminho, '<?xml version="1.0"?>'
            .'<xs:schema xmlns:xs="http://www.w3.org/2001/XMLSchema">'
            .'<xs:element name="'.$elementoRaiz.'" type="'.$tipo.'"/>'
            .'</xs:schema>');
        $this->beforeApplicationDestroyed(fn () => @unlink($caminho));

        return $caminho;
    }

    public function test_xsd_de_referencia_versionado_no_modulo_e_reconhecido(): void
    {
        config(['faturacao.saft_xsd_path' => base_path('Modules/Faturacao/resources/xsd/SAFTAO1.01_01.xsd')]);

        $validador = app(SafTValidadorXsd::class);

        $this->assertTrue($validador->disponivel());
        $this->assertTrue($validador->referenciaAdotadaVerificada());
        $this->assertSame('urn:OECD:StandardAuditFile-Tax:AO_1.01_01', $validador->namespaceAlvo());
    }

    public function test_calcula_hash_do_xsd_carregado_e_identifica_referencia_diferente(): void
    {
        $caminho = $this->xsd('AuditFile', 'xs:anyType');
        config(['faturacao.saft_xsd_path' => $caminho]);
        $validador = app(SafTValidadorXsd::class);

        $this->assertSame(hash_file('sha256', $caminho), $validador->sha256());
        $this->assertFalse($validador->referenciaAdotadaVerificada());
    }

    public function test_sem_xsd_a_validacao_recusa_em_vez_de_dar_como_valido(): void
    {
        config(['faturacao.saft_xsd_path' => sys_get_temp_dir().'/nao-existe-'.uniqid().'.xsd']);
        $validador = app(SafTValidadorXsd::class);

        $this->assertFalse($validador->disponivel());

        $this->expectException(\RuntimeException::class);
        $validador->validar('<AuditFile/>');
    }

    public function test_xml_conforme_ao_xsd_nao_tem_erros(): void
    {
        config(['faturacao.saft_xsd_path' => $this->xsd('AuditFile', 'xs:anyType')]);

        $this->assertSame([], app(SafTValidadorXsd::class)->validar('<AuditFile><Header/></AuditFile>'));
    }

    public function test_xml_nao_conforme_devolve_erros(): void
    {
        config(['faturacao.saft_xsd_path' => $this->xsd('Outro', 'xs:string')]);

        $this->assertNotEmpty(app(SafTValidadorXsd::class)->validar('<AuditFile/>'));
    }

    public function test_xml_mal_formado_devolve_erros(): void
    {
        config(['faturacao.saft_xsd_path' => $this->xsd('AuditFile', 'xs:anyType')]);

        $this->assertNotEmpty(app(SafTValidadorXsd::class)->validar('<AuditFile>'));
    }
}
