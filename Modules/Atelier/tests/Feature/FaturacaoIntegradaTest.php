<?php

namespace Modules\Atelier\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Atelier\Exceptions\PedidoException;
use Modules\Atelier\Models\Pedido;
use Modules\Atelier\Models\PedidoMaterial;
use Modules\Atelier\Services\PedidoFaturacaoService;
use Modules\Atelier\Services\PedidoStatusService;
use Modules\Core\Models\Empresa;
use Modules\Core\Services\TenantManager;
use Modules\Faturacao\Models\Cliente;
use Modules\Faturacao\Models\Produto;
use Modules\Faturacao\Models\Recibo;
use Modules\Faturacao\Services\FaturaService;
use Modules\Faturacao\Services\ReciboService;
use Modules\Faturacao\Services\StockService;
use Tests\TestCase;

/**
 * Prova a ligação entre o Atelier e o motor fiscal do Faturacao (requisito
 * B): adiantamentos sem FA ficam bloqueados; entrega → rascunho de Fatura,
 * saldo → Recibo ligado à fatura. Corre o motor fiscal REAL (numeração, hash RSA),
 * tal como CadeiaFiscalTest no módulo Faturacao — por isso gera aqui uma
 * chave RSA descartável, com o mesmo procedimento.
 */
class FaturacaoIntegradaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $recurso = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($recurso, $chavePrivadaPem);

        $caminho = sys_get_temp_dir().'/atelier-teste-'.uniqid().'.pem';
        file_put_contents($caminho, $chavePrivadaPem);

        config(['faturacao.chave_privada_path' => $caminho]);

        $this->beforeApplicationDestroyed(function () use ($caminho) {
            @unlink($caminho);
        });
    }

    /** @return array{0: Empresa, 1: Cliente} */
    protected function criarEmpresaComCliente(string $nif): array
    {
        $empresa = Empresa::create(['nome_comercial' => 'Atelier '.$nif, 'nif' => $nif]);
        app(TenantManager::class)->set($empresa->id);

        return [$empresa, Cliente::create(['empresa_id' => $empresa->id, 'nome' => 'Cliente '.$nif])];
    }

    protected function novoPedido(Cliente $cliente, float $valorOrcamento = 10000, array $materiais = []): Pedido
    {
        $empresaId = (int) $cliente->empresa_id;
        $produtoServico = Produto::create([
            'empresa_id' => $empresaId,
            'codigo' => 'AT-SRV-'.uniqid(),
            'nome' => 'Serviço de atelier',
            'unidade' => 'UN',
            'preco_unitario' => '10000.00',
            'taxa_iva' => '14',
            'ativo' => true,
            'controla_stock' => false,
            'saft_product_type' => 'S',
            'saft_product_number_code' => 'AT-SRV-'.uniqid(),
        ]);

        $pedido = Pedido::create([
            'cliente_id' => $cliente->id,
            'produto_faturacao_id' => $produtoServico->id,
            'servico_concluido_em' => now(),
            'status' => 'pronto_para_retirada',
            'tipo_servico' => 'confecao_medida',
            'descricao' => 'Vestido de noiva',
            'valor_orcamento' => $valorOrcamento,
            'taxa_iva_aplicada' => 14,
        ]);

        foreach ($materiais as $indice => $dados) {
            $produtoMaterial = Produto::create([
                'empresa_id' => $empresaId,
                'codigo' => 'AT-MAT-'.uniqid(),
                'nome' => $dados['descricao'],
                'unidade' => 'UN',
                'preco_unitario' => (string) $dados['valor_unitario'],
                'taxa_iva' => '14',
                'ativo' => true,
                'controla_stock' => true,
                'saft_product_type' => 'P',
                'saft_product_number_code' => 'AT-MAT-'.uniqid(),
            ]);

            app(StockService::class)->entrada(
                Empresa::findOrFail($empresaId),
                $produtoMaterial,
                (string) $dados['quantidade'],
                'Stock inicial da fixture de faturação do Atelier',
            );

            (new PedidoMaterial([
                'pedido_id' => $pedido->id,
                'produto_faturacao_id' => $produtoMaterial->id,
                'descricao' => $dados['descricao'],
                'quantidade' => $dados['quantidade'],
                'valor_unitario' => $dados['valor_unitario'],
                'ordem' => $indice,
            ]))->calcularValores()->save();
        }

        return $pedido->fresh();
    }

    protected function servico(): PedidoFaturacaoService
    {
        return app(PedidoFaturacaoService::class);
    }

    public function test_registo_de_sinal_fica_bloqueado_ate_fluxo_fa_homologado(): void
    {
        [, $cliente] = $this->criarEmpresaComCliente('500000001');
        $pedido = $this->novoPedido($cliente);

        try {
            $this->servico()->registarSinal($pedido, 3000, 'dinheiro');
            $this->fail('Não pode ser emitido um RC avulso como adiantamento.');
        } catch (PedidoException $e) {
            $this->assertStringContainsString('FA', $e->getMessage());
        }

        $this->assertSame(0, Recibo::withoutGlobalScopes()->count());
        $this->assertNull($pedido->fresh()->recibo_sinal_id);
    }

    public function test_fatura_final_e_um_rascunho_com_uma_linha_para_a_peca_e_uma_por_material(): void
    {
        [, $cliente] = $this->criarEmpresaComCliente('500000006');
        $pedido = $this->novoPedido($cliente, 10000, [
            ['descricao' => 'Fecho de correr', 'quantidade' => 2, 'valor_unitario' => 500],
        ]);

        $fatura = $this->servico()->gerarFaturaFinalRascunho($pedido);

        $this->assertSame('rascunho', $fatura->estado);
        $this->assertCount(2, $fatura->linhas);
        // (10000 + 2×500) = 11000 sem IVA; IVA a 14% = 1540; total = 12540.
        $this->assertEquals(11000, $fatura->valor_sem_iva);
        $this->assertEquals(1540, $fatura->valor_iva);
        $this->assertEquals(12540, $fatura->valor_total);
        $this->assertSame($fatura->id, $pedido->fresh()->fatura_id);
    }

    public function test_o_total_do_pedido_coincide_com_o_total_da_fatura_gerada(): void
    {
        [, $cliente] = $this->criarEmpresaComCliente('500000007');
        $pedido = $this->novoPedido($cliente, 8000, [
            ['descricao' => 'Linha', 'quantidade' => 3, 'valor_unitario' => 150],
            ['descricao' => 'Botões', 'quantidade' => 10, 'valor_unitario' => 25],
        ]);

        $fatura = $this->servico()->gerarFaturaFinalRascunho($pedido);

        $this->assertEquals($pedido->valorTotalComIva(), $fatura->valor_total);
    }

    public function test_nao_e_possivel_gerar_duas_faturas_finais_para_o_mesmo_pedido(): void
    {
        [, $cliente] = $this->criarEmpresaComCliente('500000008');
        $pedido = $this->novoPedido($cliente);

        $this->servico()->gerarFaturaFinalRascunho($pedido);

        $this->expectException(PedidoException::class);

        $this->servico()->gerarFaturaFinalRascunho($pedido->fresh());
    }

    public function test_pagamento_final_exige_uma_fatura_final(): void
    {
        [, $cliente] = $this->criarEmpresaComCliente('500000009');
        $pedido = $this->novoPedido($cliente);

        $this->expectException(PedidoException::class);

        $this->servico()->registarPagamentoFinal($pedido, 'dinheiro');
    }

    public function test_pagamento_final_exige_que_a_fatura_ja_tenha_sido_emitida(): void
    {
        [, $cliente] = $this->criarEmpresaComCliente('500000010');
        $pedido = $this->novoPedido($cliente);
        $this->servico()->gerarFaturaFinalRascunho($pedido); // fica em rascunho

        $this->expectException(PedidoException::class);

        $this->servico()->registarPagamentoFinal($pedido->fresh(), 'dinheiro');
    }

    public function test_pagamento_final_com_sinal_legado_sem_fa_e_bloqueado(): void
    {
        [, $cliente] = $this->criarEmpresaComCliente('500000011');
        $pedido = $this->novoPedido($cliente, 10000, [
            ['descricao' => 'Fecho de correr', 'quantidade' => 2, 'valor_unitario' => 500],
        ]);

        $reciboLegado = app(ReciboService::class)->emitir(
            (int) $pedido->empresa_id,
            (int) $pedido->cliente_id,
            '5000.00',
            'transferencia',
            null,
        );
        $pedido->update(['valor_sinal' => '5000.00', 'recibo_sinal_id' => $reciboLegado->id]);

        $fatura = $this->servico()->gerarFaturaFinalRascunho($pedido);
        app(FaturaService::class)->emitir($fatura);

        try {
            $this->servico()->registarPagamentoFinal($pedido, 'multicaixa', 'CC');
            $this->fail('Não se pode abater manualmente um RC sem FA associada.');
        } catch (PedidoException $e) {
            $this->assertStringContainsString('sinal legado', $e->getMessage());
        }

        $this->assertNull($pedido->fresh()->recibo_saldo_final_id);
    }

    public function test_sinal_legado_nao_reduz_saldo_nem_permite_entrega(): void
    {
        [, $cliente] = $this->criarEmpresaComCliente('500000014');
        $pedido = $this->novoPedido($cliente, 1000);

        $reciboLegado = app(ReciboService::class)->emitir(
            (int) $pedido->empresa_id,
            (int) $pedido->cliente_id,
            '1140.00',
            'dinheiro',
            null,
        );
        $pedido->update([
            'valor_sinal' => '1140.00',
            'recibo_sinal_id' => $reciboLegado->id,
        ]);

        $fatura = $this->servico()->gerarFaturaFinalRascunho($pedido);
        app(FaturaService::class)->emitir($fatura);
        $pedido->update(['status' => 'pronto_para_retirada']);

        $this->assertSame(114000, $pedido->fresh()->saldoEmFaltaEmCentimos());

        try {
            app(PedidoStatusService::class)->avancarPara($pedido->fresh(), 'entregue');
            $this->fail('Um RC avulso sem FA não pode liquidar a fatura final.');
        } catch (PedidoException $e) {
            $this->assertSame('pronto_para_retirada', $pedido->fresh()->status);
        }
    }

    public function test_recibo_ligado_a_ft_liquida_pedido_mesmo_sem_ponteiro_legado(): void
    {
        [, $cliente] = $this->criarEmpresaComCliente('500000015');
        $pedido = $this->novoPedido($cliente, 1000);
        $fatura = $this->servico()->gerarFaturaFinalRascunho($pedido);
        app(FaturaService::class)->emitir($fatura);

        app(ReciboService::class)->emitir(
            (int) $pedido->empresa_id,
            (int) $pedido->cliente_id,
            '1140.00',
            'transferencia',
            (int) $fatura->id,
        );
        $pedido->update(['status' => 'pronto_para_retirada']);

        $this->assertSame(0, $pedido->fresh()->saldoEmFaltaEmCentimos());

        $entregue = app(PedidoStatusService::class)->avancarPara($pedido->fresh(), 'entregue');

        $this->assertSame('entregue', $entregue->status);
    }

    public function test_pagamento_final_sem_sinal_usa_saldo_oficial_do_gateway(): void
    {
        [, $cliente] = $this->criarEmpresaComCliente('500000013');
        $pedido = $this->novoPedido($cliente, 10000);
        $fatura = $this->servico()->gerarFaturaFinalRascunho($pedido);
        app(FaturaService::class)->emitir($fatura);

        $recibo = $this->servico()->registarPagamentoFinal($pedido, 'multicaixa', 'CC');

        $this->assertTrue($recibo->estaEmitido());
        $this->assertEquals(11400, $recibo->valor);
        $this->assertSame($fatura->id, $recibo->fatura_id);
    }

    public function test_pagamento_final_sem_saldo_em_falta_e_rejeitado(): void
    {
        [, $cliente] = $this->criarEmpresaComCliente('500000012');
        $pedido = $this->novoPedido($cliente, 1000); // total com IVA = 1140

        $fatura = $this->servico()->gerarFaturaFinalRascunho($pedido);
        app(FaturaService::class)->emitir($fatura);
        app(ReciboService::class)->emitir(
            (int) $pedido->empresa_id,
            (int) $pedido->cliente_id,
            '1140.00',
            'dinheiro',
            (int) $fatura->id,
        );

        $this->expectException(PedidoException::class);

        $this->servico()->registarPagamentoFinal($pedido, 'dinheiro');
    }
}
