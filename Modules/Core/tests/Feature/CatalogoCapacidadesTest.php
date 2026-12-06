<?php

namespace Modules\Core\Tests\Feature;

use InvalidArgumentException;
use LogicException;
use Modules\Core\Contracts\CatalogoCapacidadesInterface;
use Modules\Core\Services\CatalogoCapacidades;
use Modules\Core\Support\PapeisCore;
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
}
