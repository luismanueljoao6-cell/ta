<?php

namespace Modules\Faturacao\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Empresa;
use Modules\Faturacao\Models\Cliente;
use Modules\Faturacao\Models\Fatura;
use Modules\Faturacao\Models\Produto;
use Modules\Faturacao\Services\FaturaService;
use Modules\Faturacao\Services\NotaCreditoDebitoService;
use Tests\TestCase;

class ImutabilidadeLinhasTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $recurso = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($recurso, $pem);
        $caminho = sys_get_temp_dir().'/faturacao-teste-'.uniqid().'.pem';
        file_put_contents($caminho, $pem);
        config(['faturacao.chave_privada_path' => $caminho]);
        $this->beforeApplicationDestroyed(fn () => @unlink($caminho));
    }

    protected function faturaEmitida(): Fatura
    {
        $empresa = Empresa::create(['nome_comercial' => 'Loja Imutável', 'nif' => '700000001']);
        $cliente = Cliente::create(['empresa_id' => $empresa->id, 'nome' => 'Cliente', 'nif' => null]);
        $codigo = 'IMUT-'.uniqid();
        $produto = Produto::create([
            'empresa_id' => $empresa->id,
            'codigo' => $codigo,
            'nome' => 'Serviço',
            'unidade' => 'UN',
            'preco_unitario' => '1000.00',
            'taxa_iva' => '14',
            'ativo' => true,
            'controla_stock' => false,
            'saft_product_type' => 'S',
            'saft_product_number_code' => $codigo,
        ]);
        $s = app(FaturaService::class);

        return $s->emitir($s->criarRascunho($empresa, $cliente, [
            ['produto_id' => $produto->id, 'descricao' => 'Serviço', 'quantidade' => 1, 'preco_unitario' => 1000, 'taxa_iva' => 14, 'tax_point_date' => now()->toDateString()],
        ]));
    }

    public function test_linha_de_fatura_emitida_nao_pode_ser_alterada(): void
    {
        $f = $this->faturaEmitida();
        $this->expectException(QueryException::class);
        DB::table('fatura_linhas')->where('fatura_id', $f->id)->update(['descricao' => 'adulterada']);
    }

    public function test_linha_de_fatura_emitida_nao_pode_ser_apagada(): void
    {
        $f = $this->faturaEmitida();
        $this->expectException(QueryException::class);
        DB::table('fatura_linhas')->where('fatura_id', $f->id)->delete();
    }

    public function test_nao_se_podem_acrescentar_linhas_a_fatura_emitida(): void
    {
        $f = $this->faturaEmitida();
        $this->expectException(QueryException::class);
        DB::table('fatura_linhas')->insert([
            'fatura_id' => $f->id, 'descricao' => 'extra', 'quantidade' => 1,
            'preco_unitario' => 1, 'taxa_iva' => 14, 'valor_sem_iva' => 1, 'valor_iva' => 0.14, 'valor_total' => 1.14,
        ]);
    }

    public function test_linhas_de_nota_emitida_sao_imutaveis(): void
    {
        $f = $this->faturaEmitida();
        $servico = app(NotaCreditoDebitoService::class);
        $nota = $servico->emitir($servico->criarParaAnularFatura($f, 'Erro'));

        $this->assertSame('emitida', DB::table('notas_credito_debito')->where('id', $nota->id)->value('estado'));
        $this->assertSame(1, DB::table('notas_credito_debito_linhas')->where('nota_credito_debito_id', $nota->id)->count());

        if (DB::connection()->getDriverName() === 'sqlite') {
            $trigger = DB::selectOne(
                "SELECT name FROM sqlite_master WHERE type = 'trigger' AND name = ?",
                ['notas_credito_debito_linhas_impedir_alteracao'],
            );
            $this->assertNotNull($trigger, 'O trigger SQLite de imutabilidade das linhas de notas tem de existir após as migrations.');
        }

        $this->expectException(QueryException::class);
        DB::table('notas_credito_debito_linhas')->where('nota_credito_debito_id', $nota->id)->update(['descricao' => 'x']);
    }

    public function test_cabecalho_de_nota_emitida_nao_pode_ser_alterado_por_sql_direto(): void
    {
        $f = $this->faturaEmitida();
        $servico = app(NotaCreditoDebitoService::class);
        $nota = $servico->emitir($servico->criarParaAnularFatura($f, 'Erro'));

        $this->assertSame('emitida', DB::table('notas_credito_debito')->where('id', $nota->id)->value('estado'));

        $this->expectException(QueryException::class);
        DB::table('notas_credito_debito')->where('id', $nota->id)->update(['motivo' => 'Alteração SQL direta']);
    }

    public function test_cabecalho_de_nota_emitida_nao_pode_ser_apagado_por_sql_direto(): void
    {
        $f = $this->faturaEmitida();
        $servico = app(NotaCreditoDebitoService::class);
        $nota = $servico->emitir($servico->criarParaAnularFatura($f, 'Erro'));

        $this->assertSame('emitida', DB::table('notas_credito_debito')->where('id', $nota->id)->value('estado'));

        $this->expectException(QueryException::class);
        DB::table('notas_credito_debito')->where('id', $nota->id)->delete();
    }

    public function test_numeracao_da_serie_nao_pode_retroceder(): void
    {
        $f = $this->faturaEmitida();
        $this->expectException(QueryException::class);
        DB::table('series')->where('id', $f->serie_id)->update(['ultimo_numero' => 0]);
    }
}
