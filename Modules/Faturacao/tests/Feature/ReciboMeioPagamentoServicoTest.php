<?php

namespace Modules\Faturacao\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Empresa;
use Modules\Faturacao\Models\Cliente;
use Modules\Faturacao\Models\Recibo;
use Modules\Faturacao\Services\FaturaService;
use Modules\Faturacao\Services\OrcamentoService;
use Modules\Faturacao\Services\ReciboService;
use Tests\TestCase;

/** Regras que têm de valer no serviço, mesmo quando o chamador (outro módulo) não passa pelo FormRequest. */
class ReciboMeioPagamentoServicoTest extends TestCase
{
    use RefreshDatabase;

    protected Empresa $empresa;

    protected Cliente $cliente;

    protected function setUp(): void
    {
        parent::setUp();

        $recurso = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($recurso, $pem);
        $caminho = sys_get_temp_dir().'/faturacao-meio-'.uniqid().'.pem';
        file_put_contents($caminho, $pem);
        $this->beforeApplicationDestroyed(fn () => @unlink($caminho));

        config(['faturacao.chave_privada_path' => $caminho, 'faturacao.agt.ativo' => false]);

        $this->empresa = Empresa::create(['nome_comercial' => 'Loja Meio', 'nif' => '5001636863']);
        $this->cliente = Cliente::create(['empresa_id' => $this->empresa->id, 'nome' => 'Cliente', 'nif' => null]);
    }

    public function test_recibo_com_meio_de_pagamento_desconhecido_e_recusado_sem_consumir_numero(): void
    {
        $faturas = app(FaturaService::class);
        $fatura = $faturas->emitir($faturas->criarRascunho($this->empresa, $this->cliente, [
            ['descricao' => 'Serviço', 'quantidade' => '1', 'preco_unitario' => '100.00', 'taxa_iva' => '14', 'tax_point_date' => now()->toDateString()],
        ]));

        try {
            app(ReciboService::class)->emitir($this->empresa->id, $this->cliente->id, '50.00', 'bitcoin', $fatura->id);
            $this->fail('Um meio de pagamento fora da lista devia ser recusado.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('bitcoin', $e->getMessage());
        }

        $recibo = app(ReciboService::class)->emitir($this->empresa->id, $this->cliente->id, '50.00', 'multicaixa', $fatura->id, 'CC');

        $this->assertSame(1, (int) $recibo->numero_sequencial);
    }

    public function test_snapshot_fiscal_do_recibo_congela_dados_do_emitente_adquirente_e_fatura(): void
    {
        $faturas = app(FaturaService::class);
        $fatura = $faturas->emitir($faturas->criarRascunho($this->empresa, $this->cliente, [
            ['descricao' => 'Serviço', 'quantidade' => '1', 'preco_unitario' => '100.00', 'taxa_iva' => '14', 'tax_point_date' => now()->toDateString()],
        ]));

        $recibo = app(ReciboService::class)->emitir(
            $this->empresa->id,
            $this->cliente->id,
            '50.00',
            'multicaixa',
            $fatura->id,
            'CC',
        );

        $snapshot = $recibo->fresh()->snapshot_fiscal;

        $this->assertIsArray($snapshot);
        $this->assertSame('Cliente', $snapshot['adquirente']['nome']);
        $this->assertSame('Loja Meio', $snapshot['emitente']['nome_comercial']);
        $this->assertSame('50.00', $snapshot['documento']['valor']);
        $this->assertSame('AOA', $snapshot['documento']['moeda']);
        $this->assertSame('multicaixa', $snapshot['documento']['meio_pagamento']);
        $this->assertSame($recibo->numero_documento, $snapshot['documento']['numero']);
        $this->assertSame($fatura->id, $snapshot['documento_origem']['fatura_id']);
        $this->assertIsArray($snapshot['documento_origem']['snapshot_fiscal']);

        DB::table('clientes')->where('id', $this->cliente->id)->update(['nome' => 'Cliente alterado']);
        DB::table('empresas')->where('id', $this->empresa->id)->update(['nome_comercial' => 'Loja alterada']);

        $snapshotPersistido = Recibo::withoutGlobalScopes()->findOrFail($recibo->id)->snapshot_fiscal;

        $this->assertSame('Cliente', $snapshotPersistido['adquirente']['nome']);
        $this->assertSame('Loja Meio', $snapshotPersistido['emitente']['nome_comercial']);
    }

    public function test_snapshot_fiscal_de_adiantamento_nao_depende_de_fatura(): void
    {
        $recibo = app(ReciboService::class)->emitir(
            $this->empresa->id,
            $this->cliente->id,
            '75.00',
            'transferencia',
        );

        $snapshot = $recibo->fresh()->snapshot_fiscal;

        $this->assertIsArray($snapshot);
        $this->assertSame('75.00', $snapshot['documento']['valor']);
        $this->assertSame('transferencia', $snapshot['documento']['meio_pagamento']);
        $this->assertNull($snapshot['documento_origem']);
    }

    public function test_orcamento_nao_pode_ser_criado_com_validade_no_passado(): void
    {
        $this->expectException(\DomainException::class);

        app(OrcamentoService::class)->criar($this->empresa, $this->cliente, [
            ['descricao' => 'Serviço', 'quantidade' => '1', 'preco_unitario' => '100.00', 'taxa_iva' => '14', 'tax_point_date' => now()->toDateString()],
        ], now()->subDay()->toDateString(), null);
    }
    public function test_repetir_emissao_com_a_mesma_chave_e_payload_devolve_o_recibo_original(): void
    {
        $faturas = app(FaturaService::class);
        $fatura = $faturas->emitir($faturas->criarRascunho($this->empresa, $this->cliente, [
            ['descricao' => 'Serviço', 'quantidade' => '1', 'preco_unitario' => '100.00', 'taxa_iva' => '14', 'tax_point_date' => now()->toDateString()],
        ]));

        $servico = app(ReciboService::class);
        $primeiro = $servico->emitir(
            $this->empresa->id,
            $this->cliente->id,
            '50.00',
            'multicaixa',
            $fatura->id,
            'CC',
            'pagamento-teste-0001',
        );
        $repetido = $servico->emitir(
            $this->empresa->id,
            $this->cliente->id,
            '50.00',
            'multicaixa',
            $fatura->id,
            'CC',
            'pagamento-teste-0001',
        );

        $this->assertSame($primeiro->id, $repetido->id);
        $this->assertSame($primeiro->numero_documento, $repetido->numero_documento);
        $this->assertSame(1, Recibo::withoutGlobalScopes()
            ->where('empresa_id', $this->empresa->id)
            ->where('chave_idempotencia', 'pagamento-teste-0001')
            ->count());
    }

    public function test_mesma_chave_de_idempotencia_com_payload_diferente_e_rejeitada(): void
    {
        $faturas = app(FaturaService::class);
        $fatura = $faturas->emitir($faturas->criarRascunho($this->empresa, $this->cliente, [
            ['descricao' => 'Serviço', 'quantidade' => '1', 'preco_unitario' => '100.00', 'taxa_iva' => '14', 'tax_point_date' => now()->toDateString()],
        ]));

        $servico = app(ReciboService::class);
        $servico->emitir(
            $this->empresa->id,
            $this->cliente->id,
            '50.00',
            'multicaixa',
            $fatura->id,
            'CC',
            'pagamento-teste-0002',
        );

        $this->expectException(\\DomainException::class);
        $this->expectExceptionMessage('A chave de idempotência já foi utilizada com dados diferentes.');

        $servico->emitir(
            $this->empresa->id,
            $this->cliente->id,
            '40.00',
            'multicaixa',
            $fatura->id,
            'CC',
            'pagamento-teste-0002',
        );
    }

}
