<?php

namespace Modules\Faturacao\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Empresa;
use Modules\Faturacao\Exceptions\AgtException;
use Modules\Faturacao\Models\Cliente;
use Modules\Faturacao\Models\Fatura;
use Modules\Faturacao\Services\AgtDocumentoBuilder;
use Modules\Faturacao\Services\FaturaService;
use Modules\Faturacao\Services\NotaCreditoDebitoService;
use Modules\Faturacao\Support\Jws;
use Tests\TestCase;

class NotaDebitoSemIvaTest extends TestCase
{
    use RefreshDatabase;

    protected string $diretorioChaves;

    protected string $pemChave;

    protected function setUp(): void
    {
        parent::setUp();

        $recurso = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $pemChave = '';
        openssl_pkey_export($recurso, $pemChave);
        $this->pemChave = $pemChave;
        $this->diretorioChaves = sys_get_temp_dir().'/faturacao-teste-'.uniqid();
        mkdir($this->diretorioChaves, 0700, true);
        config(['faturacao.chaves_dir' => $this->diretorioChaves]);
        $this->beforeApplicationDestroyed(function (): void {
            foreach (glob($this->diretorioChaves.'/*') ?: [] as $ficheiro) {
                @unlink($ficheiro);
            }

            @rmdir($this->diretorioChaves);
        });
    }

    protected function cenario(string $nif): array
    {
        $empresa = Empresa::create(['nome_comercial' => 'Loja '.$nif, 'nif' => $nif]);
        file_put_contents($this->diretorioChaves.'/'.$nif.'.pem', $this->pemChave);
        $cliente = Cliente::create(['empresa_id' => $empresa->id, 'nome' => 'Cliente', 'nif' => null]);

        return [$empresa, $cliente];
    }

    protected function linha(string|int $preco, string|int $taxa): array
    {
        return [['descricao' => 'Serviço', 'quantidade' => 1, 'preco_unitario' => $preco, 'taxa_iva' => $taxa, 'tax_point_date' => now()->toDateString()]];
    }

    protected function faturaEmitida(Empresa $e, Cliente $c, string|int $preco = 1000): Fatura
    {
        $s = app(FaturaService::class);

        return $s->emitir($s->criarRascunho($e, $c, $this->linha($preco, 14)));
    }

    protected function linhaCredito(Fatura $fatura, string|int $valor): array
    {
        return [[
            'fatura_linha_id' => $fatura->linhas()->firstOrFail()->id,
            'tipo_ajuste' => 'valor',
            'valor_ajuste' => $valor,
            'descricao' => 'Serviço',
            'quantidade' => 1,
            'preco_unitario' => $valor,
            'taxa_iva' => 14, 'tax_point_date' => now()->toDateString(),
        ]];
    }

    public function test_nota_de_debito_com_iva_e_rejeitada(): void
    {
        [$e, $c] = $this->cenario('610000001');

        $this->expectException(\DomainException::class);
        app(NotaCreditoDebitoService::class)->criarRascunho($e->id, $c->id, 'debito', 'Juros de mora', $this->linha(1000, 14));
    }

    public function test_nota_de_debito_sem_iva_e_emitida_sem_imposto(): void
    {
        [$e, $c] = $this->cenario('610000002');
        $servico = app(NotaCreditoDebitoService::class);

        $nota = $servico->emitir($servico->criarRascunho($e->id, $c->id, 'debito', 'Juros de mora', $this->linha(1000, 0)));

        $this->assertSame('emitida', $nota->estado);
        $this->assertSame('1000.00', $nota->valor_sem_iva);
        $this->assertSame('0.00', $nota->valor_iva);
        $this->assertSame('1000.00', $nota->valor_total);
    }

    public function test_pedido_agt_da_nota_de_debito_nao_tem_bloco_de_impostos(): void
    {
        [$e, $c] = $this->cenario('610000003');
        $servico = app(NotaCreditoDebitoService::class);
        $nota = $servico->emitir($servico->criarRascunho($e->id, $c->id, 'debito', 'Juros de mora', $this->linha(1000, 0)));

        $documento = app(AgtDocumentoBuilder::class)->construir($nota);

        $this->assertArrayNotHasKey('taxes', $documento['lines'][0]);
    }

    public function test_pedido_agt_recusa_jws_com_assinatura_adulterada(): void
    {
        [$empresa, $cliente] = $this->cenario('610000007');
        $servico = app(NotaCreditoDebitoService::class);
        $nota = $servico->emitir($servico->criarRascunho(
            $empresa->id,
            $cliente->id,
            'debito',
            'Juros de mora',
            $this->linha(1000, 0),
        ));

        $partes = explode('.', (string) $nota->hash);
        $partes[2] = Jws::base64url('assinatura adulterada');
        $nota->hash = implode('.', $partes);

        $this->expectException(AgtException::class);
        app(AgtDocumentoBuilder::class)->construir($nota);
    }

    public function test_pedido_agt_recusa_dados_fiscais_divergentes_do_payload_assinado(): void
    {
        [$empresa, $cliente] = $this->cenario('610000009');
        $servico = app(NotaCreditoDebitoService::class);
        $nota = $servico->emitir($servico->criarRascunho(
            $empresa->id,
            $cliente->id,
            'debito',
            'Juros de mora',
            $this->linha(1000, 0),
        ));
        $nota->numero_documento = 'ND ALTERADA';

        $this->expectException(AgtException::class);
        $this->expectExceptionMessage('divergem do payload originalmente assinado');
        app(AgtDocumentoBuilder::class)->construir($nota);
    }

    public function test_pedido_agt_bloqueia_documento_sem_chave_publica_historica(): void
    {
        [$empresa, $cliente] = $this->cenario('610000008');
        $servico = app(NotaCreditoDebitoService::class);
        $nota = $servico->emitir($servico->criarRascunho(
            $empresa->id,
            $cliente->id,
            'debito',
            'Juros de mora',
            $this->linha(1000, 0),
        ));

        DB::table('faturacao_chaves_publicas')
            ->where('empresa_id', $empresa->id)
            ->where('versao', $nota->chave_versao)
            ->delete();

        $this->expectException(AgtException::class);
        app(AgtDocumentoBuilder::class)->construir($nota);
    }

    public function test_configuracao_pode_voltar_a_permitir_iva_na_nota_de_debito(): void
    {
        config(['faturacao.nota_debito_liquida_iva' => true]);
        [$e, $c] = $this->cenario('610000004');

        $nota = app(NotaCreditoDebitoService::class)->criarRascunho($e->id, $c->id, 'debito', 'Encargos', $this->linha(1000, 14));

        $this->assertSame('140.00', $nota->valor_iva);
    }

    public function test_nota_de_credito_ignora_taxa_enviada_e_herda_a_taxa_original(): void
    {
        [$e, $c] = $this->cenario('610000005');
        $fatura = $this->faturaEmitida($e, $c, 1000);
        $nc = app(NotaCreditoDebitoService::class);

        $rascunho = $nc->criarRascunho($e->id, $c->id, 'credito', 'Ajuste', [[
            'fatura_linha_id' => $fatura->linhas()->firstOrFail()->id,
            'tipo_ajuste' => 'valor',
            'valor_ajuste' => '900.00',
            'descricao' => 'Descrição adulterada',
            'quantidade' => 1,
            'preco_unitario' => '900.00',
            'taxa_iva' => 0,
            'motivo_isencao' => 'M10',
        ]], $fatura->id);

        $this->assertSame('14.00', $rascunho->linhas->first()->taxa_iva);
        $this->assertNull($rascunho->linhas->first()->motivo_isencao);
    }

    public function test_notas_de_credito_parciais_acumulam_ate_ao_limite_da_taxa(): void
    {
        [$e, $c] = $this->cenario('610000006');
        $fatura = $this->faturaEmitida($e, $c, 1000);
        $nc = app(NotaCreditoDebitoService::class);

        $primeira = $nc->emitir($nc->criarRascunho($e->id, $c->id, 'credito', 'Parcial 1', $this->linhaCredito($fatura, 500), $fatura->id));
        $segunda = $nc->emitir($nc->criarRascunho($e->id, $c->id, 'credito', 'Parcial 2', $this->linhaCredito($fatura, 500), $fatura->id));

        $this->assertSame('emitida', $primeira->estado);
        $this->assertSame('emitida', $segunda->estado);

        $terceira = $nc->criarRascunho($e->id, $c->id, 'credito', 'Excesso', $this->linhaCredito($fatura, 1), $fatura->id);

        $this->expectException(\DomainException::class);
        $nc->emitir($terceira);
    }
}
