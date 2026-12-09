<?php

namespace Modules\Faturacao\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Empresa;
use Modules\Faturacao\Models\Cliente;
use Modules\Faturacao\Models\Fatura;
use Modules\Faturacao\Models\Produto;
use Modules\Faturacao\Services\AbatimentoAdiantamentoService;
use Modules\Faturacao\Services\FaturaService;
use Modules\Faturacao\Services\NotaCreditoDebitoService;
use Modules\Faturacao\Services\ReciboService;
use Modules\Faturacao\Services\SafTPreValidacao;
use Tests\TestCase;

/**
 * Fase 11 da PR #33 — integração fiscal ponta a ponta.
 *
 * Prova a coerência interna entre adiantamentos, abatimentos, faturas, notas e recibos.
 * A exportação SAF-T permanece bloqueada enquanto a representação de FA/Payments
 * e os dados do produtor não estiverem homologados.
 */
class FluxoFiscalIntegradoTest extends TestCase
{
    use RefreshDatabase;

    protected Empresa $empresa;

    protected Cliente $cliente;

    protected string $tmp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmp = sys_get_temp_dir().'/fluxo-fiscal-'.uniqid();
        mkdir($this->tmp);
        $this->beforeApplicationDestroyed(function () {
            foreach (glob($this->tmp.'/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($this->tmp);
        });

        $recurso = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($recurso, $pem);
        file_put_contents($this->tmp.'/chave.pem', $pem);

        config([
            'faturacao.chaves_dir' => $this->tmp,
            'faturacao.chave_privada_path' => $this->tmp.'/chave.pem',
            'faturacao.agt.ativo' => false,
            'faturacao.taxas_iva_permitidas' => [14.0, 0.0],
        ]);

        $this->empresa = Empresa::create([
            'nome_comercial' => 'Loja A',
            'nif' => '5001636863',
            'numero_registo_comercial' => 'RC-5001636863',
            'morada' => 'Rua de Teste, 1',
            'municipio' => 'Luanda',
            'provincia' => 'Luanda',
            'configuracoes' => ['faturacao' => ['saft_tax_entity' => '1']],
        ]);
        file_put_contents($this->tmp.'/'.$this->empresa->nif.'.pem', $pem);
        $this->cliente = Cliente::create([
            'empresa_id' => $this->empresa->id,
            'nome' => 'Cliente A',
            'nif' => null,
            'pais' => 'AO',
            'morada' => 'Luanda',
            'morada_detalhe' => 'Rua de Teste, 2',
            'morada_cidade' => 'Luanda',
            'morada_provincia' => 'Luanda',
            'saft_self_billing_indicator' => false,
        ]);
    }

    protected function produtoFiscal(Empresa $empresa, string $nome): Produto
    {
        $codigo = 'FLUXO-'.uniqid();

        return Produto::create([
            'empresa_id' => $empresa->id,
            'codigo' => $codigo,
            'nome' => $nome,
            'unidade' => 'UN',
            'preco_unitario' => '1000.00',
            'taxa_iva' => '14',
            'ativo' => true,
            'controla_stock' => false,
            'saft_product_type' => 'S',
            'saft_product_number_code' => $codigo,
        ]);
    }

    protected function garantirChaveDaEmpresa(Empresa $empresa): void
    {
        $caminho = $this->tmp.'/'.$empresa->nif.'.pem';

        if (! is_file($caminho)) {
            copy($this->tmp.'/chave.pem', $caminho);
        }
    }

    /** FA de 1140.00 (1000 + 14%), emitido e totalmente recebido. */
    protected function adiantamentoRecebido(?Empresa $empresa = null, ?Cliente $cliente = null): Fatura
    {
        $empresa ??= $this->empresa;
        $cliente ??= $this->cliente;
        $this->garantirChaveDaEmpresa($empresa);

        $faturas = app(FaturaService::class);
        $produto = $this->produtoFiscal($empresa, 'Adiantamento');
        $fa = $faturas->emitir($faturas->criarRascunhoAdiantamento($empresa, $cliente, [
            ['produto_id' => $produto->id, 'descricao' => 'Adiantamento', 'quantidade' => 1, 'preco_unitario' => '1000.00', 'taxa_iva' => 14, 'tax_point_date' => now()->toDateString()],
        ]));

        app(ReciboService::class)->emitir($empresa->id, $cliente->id, '1140.00', 'dinheiro', $fa->id);

        return Fatura::withoutGlobalScopes()->findOrFail($fa->id);
    }

    /** FT de 1140.00 (1000 + 14%), emitida e por pagar. */
    protected function faturaFinal(?Empresa $empresa = null, ?Cliente $cliente = null): Fatura
    {
        $empresa ??= $this->empresa;
        $cliente ??= $this->cliente;
        $this->garantirChaveDaEmpresa($empresa);

        $faturas = app(FaturaService::class);
        $produto = $this->produtoFiscal($empresa, 'Venda final');
        $ft = $faturas->emitir($faturas->criarRascunho($empresa, $cliente, [
            ['produto_id' => $produto->id, 'descricao' => 'Venda final', 'quantidade' => 1, 'preco_unitario' => '1000.00', 'taxa_iva' => 14, 'tax_point_date' => now()->toDateString()],
        ]));

        return Fatura::withoutGlobalScopes()->findOrFail($ft->id);
    }

    public function test_ciclo_completo_adiantamento_abatimento_fatura_final_reconcilia_e_bloqueia_saft_nao_homologado(): void
    {
        $recibos = app(ReciboService::class);
        $notas = app(NotaCreditoDebitoService::class);

        $fa = $this->adiantamentoRecebido();
        $ft = $this->faturaFinal();

        // Abate 500.00 do adiantamento na fatura final: o saldo da FT desce para 640.00.
        $abatimento = app(AbatimentoAdiantamentoService::class)
            ->abater($this->empresa->id, $fa->id, $ft->id, '500.00', 'chave-ciclo-0001');
        $this->assertSame(50000, (int) $abatimento['valor_centimos']);
        $this->assertSame(64000, (int) $recibos->resumoDaFatura(Fatura::withoutGlobalScopes()->findOrFail($ft->id))['saldo']);

        // O cliente paga o restante e a FT fica liquidada.
        $recibos->emitir($this->empresa->id, $this->cliente->id, '640.00', 'transferencia', $ft->id);
        $this->assertSame(0, (int) $recibos->resumoDaFatura(Fatura::withoutGlobalScopes()->findOrFail($ft->id))['saldo']);

        // Nota de crédito parcial sobre a parte do adiantamento ainda não abatida.
        $nota = $notas->emitir($notas->criarRascunho(
            $this->empresa->id,
            $this->cliente->id,
            'credito',
            'Ajuste',
            [['fatura_linha_id' => $fa->linhas()->firstOrFail()->id, 'tipo_ajuste' => 'valor', 'valor_ajuste' => '100.00', 'descricao' => 'Correção', 'quantidade' => 1, 'preco_unitario' => '100.00', 'taxa_iva' => 14, 'tax_point_date' => now()->toDateString()]],
            $fa->id,
        ));
        $this->assertSame('emitida', $nota->estado);

        // A reconciliação interna é válida, mas a exportação não pode fingir
        // que FA e Payments já têm representação SAF-T homologada.
        $erros = app(SafTPreValidacao::class)->validar($this->empresa, now()->startOfYear(), now()->endOfYear());
        $this->assertNotEmpty($erros);
        $this->assertTrue(collect($erros)->contains(
            fn (string $erro): bool => str_contains($erro, 'FA ') && str_contains($erro, 'InvoiceType'),
        ));
        $this->assertTrue(collect($erros)->contains(
            fn (string $erro): bool => str_contains($erro, 'serializador SAF-T de Payments'),
        ));
    }

    public function test_abatimento_repetido_com_a_mesma_chave_devolve_o_original_sem_duplicar(): void
    {
        $fa = $this->adiantamentoRecebido();
        $ft = $this->faturaFinal();
        $servico = app(AbatimentoAdiantamentoService::class);

        $primeiro = $servico->abater($this->empresa->id, $fa->id, $ft->id, '500.00', 'chave-idem-0001');
        $segundo = $servico->abater($this->empresa->id, $fa->id, $ft->id, '500.00', 'chave-idem-0001');

        $this->assertSame((int) $primeiro['id'], (int) $segundo['id']);
        $this->assertSame(1, DB::table('adiantamento_abatimentos')->where('empresa_id', $this->empresa->id)->count());

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Chave de idempotência reutilizada com dados diferentes.');

        $servico->abater($this->empresa->id, $fa->id, $ft->id, '400.00', 'chave-idem-0001');
    }

    public function test_documentos_e_abatimentos_ficam_isolados_por_empresa(): void
    {
        $empresaB = Empresa::create(['nome_comercial' => 'Loja B', 'nif' => '5001636864']);
        $clienteB = Cliente::create(['empresa_id' => $empresaB->id, 'nome' => 'Cliente B', 'nif' => null]);

        $fa = $this->adiantamentoRecebido();
        $this->faturaFinal($empresaB, $clienteB);
        $this->faturaFinal($empresaB, $clienteB);

        // A empresa A só tem o seu adiantamento e recibo; B só tem as duas FT.
        $this->assertSame(1, Fatura::withoutGlobalScopes()->where('empresa_id', $this->empresa->id)->where('numero_documento', 'like', 'FA %')->count());
        $this->assertSame(0, Fatura::withoutGlobalScopes()->where('empresa_id', $this->empresa->id)->where('numero_documento', 'like', 'FT %')->count());
        $this->assertSame(0, Fatura::withoutGlobalScopes()->where('empresa_id', $empresaB->id)->where('numero_documento', 'like', 'FA %')->count());
        $this->assertSame(2, Fatura::withoutGlobalScopes()->where('empresa_id', $empresaB->id)->where('numero_documento', 'like', 'FT %')->count());
        $this->assertSame(1, DB::table('recibos')->where('empresa_id', $this->empresa->id)->count());
        $this->assertSame(0, DB::table('recibos')->where('empresa_id', $empresaB->id)->count());

        // A pré-validação identifica o bloqueio de FA/Payments só na empresa que os possui.
        $validacao = app(SafTPreValidacao::class);
        $errosA = $validacao->validar($this->empresa, now()->startOfYear(), now()->endOfYear());
        $errosB = $validacao->validar($empresaB, now()->startOfYear(), now()->endOfYear());
        $this->assertTrue(collect($errosA)->contains(fn (string $erro): bool => str_contains($erro, 'FA ') && str_contains($erro, 'InvoiceType')));
        $this->assertTrue(collect($errosA)->contains(fn (string $erro): bool => str_contains($erro, 'serializador SAF-T de Payments')));
        $this->assertFalse(collect($errosB)->contains(fn (string $erro): bool => str_contains($erro, 'FA ') && str_contains($erro, 'InvoiceType')));
        $this->assertFalse(collect($errosB)->contains(fn (string $erro): bool => str_contains($erro, 'serializador SAF-T de Payments')));

        // Um abatimento nunca liga documentos de empresas diferentes.
        $ftB = Fatura::withoutGlobalScopes()->where('empresa_id', $empresaB->id)->firstOrFail();

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('As duas faturas têm de existir nesta empresa.');

        app(AbatimentoAdiantamentoService::class)->abater($this->empresa->id, $fa->id, $ftB->id, '100.00', 'chave-cross-0001');
    }

    public function test_representacao_fiscal_do_abatimento_aguarda_a_especificacao_da_agt(): void
    {
        $this->markTestIncomplete(
            'Em aberto (auditoria PR #33, ponto 2.1): o abatimento de adiantamentos é hoje contabilidade '.
            'interna e não gera documento fiscal nem entra na comunicação AGT/SAF-T. A representação '.
            'correta (FA, abatimento na FT, SAF-T) depende da especificação oficial da AGT. '.
            'Quando estiver definida, este teste passa a reconciliar documentos e valores.'
        );
    }
}
