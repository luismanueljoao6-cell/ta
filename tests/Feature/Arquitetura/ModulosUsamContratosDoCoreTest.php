<?php

namespace Tests\Feature\Arquitetura;

use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

class ModulosUsamContratosDoCoreTest extends TestCase
{
    public function test_o_uso_direto_do_tenant_manager_fora_do_core_so_diminui(): void
    {
        $baseline = json_decode(
            (string) file_get_contents(base_path('tests/Fixtures/arquitetura-tenant-manager.json')),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $atuais = [];
        $pastas = array_filter(
            glob(base_path('Modules/*/app')) ?: [],
            fn (string $pasta): bool => basename(dirname($pasta)) !== 'Core',
        );

        foreach (Finder::create()->files()->name('*.php')->in($pastas) as $ficheiro) {
            if (preg_match('/\bTenantManager\b/', $ficheiro->getContents()) === 1) {
                $atuais[] = str_replace(base_path().DIRECTORY_SEPARATOR, '', $ficheiro->getPathname());
            }
        }

        sort($atuais);

        $this->assertSame([], array_values(array_diff($atuais, $baseline)),
            'Ficheiro novo a usar TenantManager fora do Core; injeta TenantContextInterface.');
        $this->assertSame([], array_values(array_diff($baseline, $atuais)),
            'Remove da baseline os ficheiros que já não usam TenantManager.');
    }

    public function test_a_aplicacao_raiz_nao_referencia_classes_de_outros_modulos(): void
    {
        $bootstrap = (string) file_get_contents(base_path('bootstrap/app.php'));

        $this->assertSame(0, preg_match('/Modules\\\\(?!Core\\\\)\w+/', $bootstrap),
            'bootstrap/app.php só pode conhecer o Core.');
    }

    public function test_os_comandos_dos_modulos_estao_registados_pelos_proprios_modulos(): void
    {
        $registados = array_keys(Artisan::all());

        foreach ([
            'core:provisionar-servicos',
            'faturacao:verificar-cadeia',
            'faturacao:agt-solicitar-serie',
            'faturacao:agt-listar-series',
            'faturacao:agt-sincronizar',
            'faturacao:agt-corrigir',
            'faturacao:agt-reenviar',
            'faturacao:verificar-chaves',
            'faturacao:saft-validar',
            'faturacao:saft-auditar-snapshots',
        ] as $comando) {
            $this->assertContains($comando, $registados, 'Comando não registado: '.$comando);
        }
    }
}
