<?php

namespace Modules\Atelier\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Atelier\Exceptions\PedidoException;
use Modules\Atelier\Models\Pedido;
use Modules\Atelier\Services\PedidoFaturacaoService;
use Modules\Core\Models\Empresa;
use Modules\Core\Services\TenantManager;
use Modules\Faturacao\Models\Cliente;
use Modules\Faturacao\Models\Produto;
use Modules\Faturacao\Models\Recibo;
use Modules\Faturacao\Services\FaturaService;
use Tests\TestCase;

/**
 * Simula o duplo clique: o segundo pedido chega com um modelo carregado
 * ANTES de o primeiro ter terminado (por isso desatualizado).
 */
class FaturacaoConcorrenciaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $recurso = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($recurso, $chavePrivadaPem);

        $caminho = sys_get_temp_dir().'/atelier-conc-'.uniqid().'.pem';
        file_put_contents($caminho, $chavePrivadaPem);
        config(['faturacao.chave_privada_path' => $caminho]);

        $this->beforeApplicationDestroyed(function () use ($caminho) {
            @unlink($caminho);
        });
    }

    protected function novoPedido(string $nif, string|int $valor = 1000): Pedido
    {
        $empresa = Empresa::create(['nome_comercial' => 'Atelier '.$nif, 'nif' => $nif]);
        app(TenantManager::class)->set($empresa->id);
        $cliente = Cliente::create(['empresa_id' => $empresa->id, 'nome' => 'Cliente '.$nif]);
        $produto = Produto::create([
            'empresa_id' => $empresa->id,
            'codigo' => 'AT-SRV-'.uniqid(),
            'nome' => 'Serviço de atelier',
            'unidade' => 'UN',
            'preco_unitario' => (string) $valor,
            'taxa_iva' => '14',
            'ativo' => true,
            'controla_stock' => false,
            'saft_product_type' => 'S',
            'saft_product_number_code' => 'AT-SRV-'.uniqid(),
        ]);

        return Pedido::create([
            'cliente_id' => $cliente->id,
            'produto_faturacao_id' => $produto->id,
            'servico_concluido_em' => now(),
            'status' => 'pronto_para_retirada',
            'tipo_servico' => 'confecao_medida',
            'descricao' => 'Vestido',
            'valor_orcamento' => $valor,
            'taxa_iva_aplicada' => 14,
        ])->fresh(); // total com IVA = 1140
    }

    protected function servico(): PedidoFaturacaoService
    {
        return app(PedidoFaturacaoService::class);
    }

    public function test_registo_de_sinal_e_bloqueado_sem_gerar_recibo_avulso(): void
    {
        $pedido = $this->novoPedido('500000101');

        try {
            $this->servico()->registarSinal($pedido, 500, 'dinheiro');
            $this->fail('O adiantamento não pode ser registado como RC avulso.');
        } catch (PedidoException $e) {
            $this->assertStringContainsString('FA', $e->getMessage());
        }

        $this->assertSame(0, Recibo::withoutGlobalScopes()->count());
        $this->assertNull($pedido->fresh()->recibo_sinal_id);
    }

    public function test_pagamento_do_saldo_so_pode_ser_registado_uma_vez(): void
    {
        $pedido = $this->novoPedido('500000104');
        $fatura = $this->servico()->gerarFaturaFinalRascunho($pedido);
        $fatura = app(FaturaService::class)->emitir($fatura);

        $desatualizado = Pedido::withoutGlobalScopes()->find($pedido->id);

        $recibo = $this->servico()->registarPagamentoFinal($pedido, 'dinheiro');

        $this->assertEquals((float) $fatura->valor_total, (float) $recibo->valor, 'O recibo do saldo usa o total da fatura emitida.');

        try {
            $this->servico()->registarPagamentoFinal($desatualizado, 'dinheiro');
            $this->fail('O segundo pagamento do saldo devia ter sido rejeitado.');
        } catch (PedidoException) {
            $this->assertSame(1, Recibo::withoutGlobalScopes()->count());
        }
    }

    public function test_segunda_fatura_final_com_modelo_desatualizado_e_rejeitada(): void
    {
        $pedido = $this->novoPedido('500000105');
        $desatualizado = Pedido::withoutGlobalScopes()->find($pedido->id);

        $this->servico()->gerarFaturaFinalRascunho($pedido);

        $this->expectException(PedidoException::class);

        $this->servico()->gerarFaturaFinalRascunho($desatualizado);
    }

    public function test_mecanismo_multicaixa_e_conservado_no_pagamento_final(): void
    {
        $pedido = $this->novoPedido('500000106');
        $fatura = $this->servico()->gerarFaturaFinalRascunho($pedido);
        $fatura = app(FaturaService::class)->emitir($fatura);

        $recibo = $this->servico()->registarPagamentoFinal($pedido, 'multicaixa', 'MB');

        $this->assertSame('MB', $recibo->saft_payment_mechanism);
        $this->assertSame('MB', $recibo->snapshot_fiscal['documento']['saft_payment_mechanism'] ?? null);
    }
}
