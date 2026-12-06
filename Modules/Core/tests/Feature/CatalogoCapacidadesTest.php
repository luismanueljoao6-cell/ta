<?php

namespace Modules\Core\Tests\Feature;

use InvalidArgumentException;
use LogicException;
use Modules\Armazem\Support\PapeisArmazem;
use Modules\Atelier\Support\PapeisAtelier;
use Modules\Core\Contracts\CatalogoCapacidadesInterface;
use Modules\Core\Services\CatalogoCapacidades;
use Modules\Core\Support\PapeisCore;
use Modules\EstudioMusica\Support\PapeisEstudio;
use Modules\Faturacao\Support\PapeisFaturacao;
use Tests\TestCase;

class CatalogoCapacidadesTest extends TestCase
{
    public function test_catalogo_core_fica_disponivel_pelo_contrato(): void
    {
        $catalogo = app(CatalogoCapacidadesInterface::class);

        $capacidade = $catalogo->encontrar(PapeisCore::UTILIZADORES_VER);

        $this->assertNotNull($capacidade);
        $this->assertSame('core', $capacidade['modulo']);
        $this->assertSame('Consultar utilizadores da empresa', $capacidade['descricao']);
        $this->assertTrue($capacidade['delegavel']);
        $this->assertFalse($capacidade['reservada']);
    }

    public function test_catalogo_separa_capacidades_por_modulo_e_ordena_resultados(): void
    {
        $catalogo = new CatalogoCapacidades;
        $catalogo->registar('armazem', [
            'armazem.stock.ver' => [
                'descricao' => 'Consultar stock',
                'delegavel' => false,
                'reservada' => false,
            ],
        ]);
        $catalogo->registar('core', [
            'core.utilizadores.ver' => [
                'descricao' => 'Consultar utilizadores',
                'delegavel' => true,
                'reservada' => false,
            ],
        ]);

        $this->assertSame(['armazem', 'core'], array_column($catalogo->todas(), 'modulo'));
        $this->assertCount(1, $catalogo->doModulo('armazem'));
        $this->assertNull($catalogo->encontrar('faturacao.documentos.emitir'));
    }

    public function test_registo_invalido_nao_deixa_capacidades_parciais(): void
    {
        $catalogo = new CatalogoCapacidades;

        try {
            $catalogo->registar('core', [
                'core.utilizadores.ver' => [
                    'descricao' => 'Consultar utilizadores',
                    'delegavel' => true,
                    'reservada' => false,
                ],
                'armazem.stock.ver' => [
                    'descricao' => 'Consultar stock',
                    'delegavel' => false,
                    'reservada' => false,
                ],
            ]);
            self::fail('O registo devia rejeitar a capacidade de outro módulo.');
        } catch (InvalidArgumentException) {
            $this->assertSame([], $catalogo->todas());
        }
    }

    public function test_catalogo_recusa_capacidade_de_outro_modulo(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new CatalogoCapacidades)->registar('core', [
            'armazem.stock.ver' => [
                'descricao' => 'Consultar stock',
                'delegavel' => false,
                'reservada' => false,
            ],
        ]);
    }

    public function test_catalogo_recusa_identificador_duplicado(): void
    {
        $catalogo = new CatalogoCapacidades;
        $dados = [
            'core.utilizadores.ver' => [
                'descricao' => 'Consultar utilizadores',
                'delegavel' => true,
                'reservada' => false,
            ],
        ];
        $catalogo->registar('core', $dados);

        $this->expectException(LogicException::class);
        $catalogo->registar('core', $dados);
    }

    public function test_catalogo_recusa_capacidade_delegavel_e_reservada(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new CatalogoCapacidades)->registar('core', [
            'core.empresa.gerir' => [
                'descricao' => 'Gerir empresa',
                'delegavel' => true,
                'reservada' => true,
            ],
        ]);
    }

    public function test_modulos_registam_todas_as_suas_capacidades_sem_alterar_a_matriz(): void
    {
        $catalogo = app(CatalogoCapacidadesInterface::class);

        $esperadas = [
            'armazem' => PapeisArmazem::PERMISSOES,
            'atelier' => PapeisAtelier::PERMISSOES,
            'estudiomusica' => array_merge(PapeisEstudio::PERMISSOES, PapeisEstudio::PERMISSOES_ADMINISTRACAO),
            'faturacao' => PapeisFaturacao::PERMISSOES,
        ];

        foreach ($esperadas as $modulo => $ids) {
            $registadas = array_column($catalogo->doModulo($modulo), 'id');
            $this->assertEqualsCanonicalizing($ids, $registadas, "O catálogo do módulo [{$modulo}] está incompleto ou contém extras.");
        }

        $fiscal = $catalogo->encontrar(PapeisFaturacao::FISCAL_GERIR);
        $this->assertNotNull($fiscal);
        $this->assertFalse($fiscal['delegavel']);
        $this->assertTrue($fiscal['reservada']);

        $financeiroAtelier = $catalogo->encontrar('atelier.pedidos.financeiro');
        $this->assertNotNull($financeiroAtelier);
        $this->assertFalse($financeiroAtelier['delegavel']);
        $this->assertFalse($financeiroAtelier['reservada']);

        $configuracaoArmazem = $catalogo->encontrar('armazem.gerir');
        $this->assertNotNull($configuracaoArmazem);
        $this->assertFalse($configuracaoArmazem['delegavel']);
        $this->assertTrue($configuracaoArmazem['reservada']);

        $marketingEstudio = $catalogo->encontrar('estudiomusica.gerir-marketing');
        $this->assertNotNull($marketingEstudio);
        $this->assertTrue($marketingEstudio['delegavel']);
        $this->assertFalse($marketingEstudio['reservada']);

        $estadoProjetoEstudio = $catalogo->encontrar('estudiomusica.atualizar-estado-projeto');
        $this->assertNotNull($estadoProjetoEstudio);
        $this->assertTrue($estadoProjetoEstudio['delegavel']);
        $this->assertFalse($estadoProjetoEstudio['reservada']);

        $checkinCheckoutEstudio = $catalogo->encontrar('estudiomusica.checkin-checkout');
        $this->assertNotNull($checkinCheckoutEstudio);
        $this->assertTrue($checkinCheckoutEstudio['delegavel']);
        $this->assertFalse($checkinCheckoutEstudio['reservada']);
    }
}
