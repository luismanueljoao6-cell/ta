<?php

namespace Modules\EstudioMusica\Tests\Feature;

use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Core\Models\Empresa;
use Modules\Core\Services\TenantManager;
use Modules\EstudioMusica\Http\Controllers\ProjetoMusicalController;
use Modules\EstudioMusica\Models\CupomDesconto;
use Modules\EstudioMusica\Models\ProjetoMusical;
use Modules\EstudioMusica\Models\SalaEstudio;
use Modules\EstudioMusica\Models\SessaoEstudio;
use Modules\EstudioMusica\Services\FaturacaoEstudioService;
use Modules\EstudioMusica\Tests\Support\CriaDocumentosFiscais;
use Modules\Faturacao\Contracts\FaturacaoGateway;
use Modules\Faturacao\Models\Cliente;
use Modules\Faturacao\Models\NotaCreditoDebito;
use Modules\Faturacao\Models\Produto;
use Modules\Faturacao\Models\Recibo;
use Modules\Faturacao\Models\Serie;
use Modules\Faturacao\Services\NotaCreditoDebitoService;
use Modules\Faturacao\Services\ReciboService;
use Tests\TestCase;

require_once __DIR__.'/../Support/CriaDocumentosFiscais.php';

/**
 * Faturação do Estúdio contra o motor REAL do Faturação (emissão, notas de
 * crédito e recibos): o que é faturado, creditado e recebido tem de bater
 * certo com o que o projeto considera "devido" e "quitado".
 */
class FaturacaoEstudioTest extends TestCase
{
    use CriaDocumentosFiscais;
    use RefreshDatabase;

    protected Empresa $empresa;

    protected Cliente $cliente;

    protected FaturacaoEstudioService $faturacao;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararChaveFiscal();
        config([
            'faturacao.taxa_iva_geral' => 14.0,
            'faturacao.agt.ativo' => false,
            'faturacao.agt.software.signature_version' => 1,
        ]);

        $this->empresa = Empresa::create(['nome_comercial' => 'Estúdio Faturação', 'nif' => '400000031']);
        app(TenantManager::class)->set($this->empresa->id);

        $this->cliente = Cliente::create(['empresa_id' => $this->empresa->id, 'nome' => 'Artista Faturação']);
        $this->faturacao = app(FaturacaoEstudioService::class);
    }

    protected function produtoServico(string $codigo = 'EST-SRV'): Produto
    {
        return Produto::create([
            'empresa_id' => $this->empresa->id,
            'codigo' => $codigo.'-'.uniqid(),
            'nome' => 'Serviço de estúdio',
            'unidade' => 'UN',
            'preco_unitario' => '10000.00',
            'taxa_iva' => '14',
            'ativo' => true,
            'controla_stock' => false,
            'saft_product_type' => 'S',
            'saft_product_number_code' => $codigo.'-'.uniqid(),
        ]);
    }

    protected function projeto(string $tipo = 'pacote', array $extra = []): ProjetoMusical
    {
        $dados = array_merge([
            'empresa_id' => $this->empresa->id,
            'cliente_id' => $this->cliente->id,
            'nome' => 'Projeto Faturação',
            'tipo_cobranca' => $tipo,
            'valor_pacote' => $tipo === 'pacote' ? 100000 : null,
            'percentual_sinal' => 40,
        ], $extra);

        if ($tipo === 'pacote' && empty($dados['produto_faturacao_id'])) {
            $dados['produto_faturacao_id'] = $this->produtoServico()->id;
        }

        return ProjetoMusical::create($dados);
    }

    protected function reciboDeOutraEmpresa(ProjetoMusical $projeto): Recibo
    {
        $outraEmpresa = Empresa::create(['nome_comercial' => 'Outro Estúdio de Recibos', 'nif' => '400000039']);

        return app(TenantManager::class)->semTenant(function () use ($outraEmpresa) {
            $outroCliente = Cliente::create([
                'empresa_id' => $outraEmpresa->id,
                'nome' => 'Outro Artista de Recibos',
            ]);
            $faturaAlheia = $this->faturaEmitida($outraEmpresa->id, $outroCliente->id, 1140);

            return $this->reciboEmitido($faturaAlheia, '1140.00');
        });
    }

    protected function concluirProjeto(ProjetoMusical $projeto): ProjetoMusical
    {
        $projeto->forceFill(['estado' => 'concluido', 'concluido_em' => now()])->save();

        return $projeto->fresh();
    }

    protected function anularComNotaDeCredito($fatura): void
    {
        $notas = app(NotaCreditoDebitoService::class);
        $notas->emitir($notas->criarParaAnularFatura($fatura, 'Emitida por engano'));
    }

    protected function notaDebitoEmitida($fatura, string $valor): NotaCreditoDebito
    {
        $numero = $this->proximoNumeroDocumento('ND');
        $serie = $this->serieDeTeste('ND', (int) $fatura->empresa_id);

        $nota = new NotaCreditoDebito;
        $nota->forceFill([
            'empresa_id' => $fatura->empresa_id,
            'serie_id' => $serie->id,
            'cliente_id' => $fatura->cliente_id,
            'fatura_id' => $fatura->id,
            'tipo' => 'debito',
            'motivo' => 'Ajuste de teste',
            'numero_sequencial' => $numero,
            'numero_documento' => "ND T2026/{$numero}",
            'estado' => 'emitida',
            'valor_total' => $valor,
            'valor_sem_iva' => $valor,
            'valor_iva' => '0.00',
        ])->save();

        return $nota;
    }

    protected function sessaoConcluida(int $minutos, ?ProjetoMusical $projeto = null, float $precoHora = 5000): SessaoEstudio
    {
        $produto = $this->produtoServico('EST-SALA');
        $sala = SalaEstudio::create([
            'empresa_id' => $this->empresa->id,
            'nome' => 'Sala A',
            'preco_hora' => $precoHora,
            'produto_faturacao_id' => $produto->id,
        ]);
        $inicio = Carbon::parse('2026-10-20 10:00:00');

        $sessao = new SessaoEstudio;
        $sessao->forceFill([
            'empresa_id' => $this->empresa->id,
            'sala_estudio_id' => $sala->id,
            'cliente_id' => $this->cliente->id,
            'projeto_musical_id' => $projeto?->id,
            'tipo_servico' => 'mixagem',
            'inicio_previsto' => $inicio,
            'fim_previsto' => $inicio->copy()->addMinutes($minutos),
            'inicio_real' => $inicio,
            'fim_real' => $inicio->copy()->addMinutes($minutos),
            'estado' => 'concluida',
        ])->save();

        return $sessao;
    }

    public function test_pagina_preserva_chave_idempotente_da_fatura_apos_redirecionamento(): void
    {
        $projeto = $this->projeto('hora');
        $fatura = $this->faturaEmitida($this->empresa->id, $this->cliente->id, 30000);
        $projeto->faturas()->attach($fatura->id, ['tipo' => 'avulso']);
        $chave = (string) Str::uuid();

        $request = Request::create('/');
        $request->setLaravelSession(app('session.store'));
        $request->session()->flashInput([
            'fatura_id' => $fatura->id,
            'chave_idempotencia' => $chave,
            'meio_pagamento' => 'transferencia',
        ]);

        $view = app(ProjetoMusicalController::class)->show($request, $projeto->id);

        $this->assertSame($chave, $view->getData()['chavesIdempotencia'][$fatura->id]);
    }

    public function test_sinal_fica_bloqueado_e_factura_final_so_sai_apos_conclusao(): void
    {
        $projeto = $this->projeto();

        try {
            $this->faturacao->gerarFaturaSinal($projeto);
            $this->fail('O sinal não pode ser emitido como FT.');
        } catch (\DomainException $exception) {
            $this->assertStringContainsString('FA', $exception->getMessage());
        }

        $this->concluirProjeto($projeto);
        $fatura = $this->faturacao->gerarFaturaSaldoFinal($projeto);

        $this->assertSame('114000.00', $fatura->valor_total);
        $this->assertSame('SG', $fatura->linhas()->firstOrFail()->operation_type);
        $this->assertSame(114000.0, $projeto->valorDevido());
    }

    public function test_sinal_permanece_bloqueado_ate_suporte_fiscal_de_adiantamento(): void
    {
        $this->expectException(\DomainException::class);
        $this->faturacao->gerarFaturaSinal($this->projeto());
    }

    public function test_anular_a_factura_final_permite_refaturar_o_pacote_completo(): void
    {
        $projeto = $this->concluirProjeto($this->projeto());
        $fatura = $this->faturacao->gerarFaturaSaldoFinal($projeto);

        $this->anularComNotaDeCredito($fatura);

        $novaFatura = $this->faturacao->gerarFaturaSaldoFinal($projeto);

        $this->assertSame('114000.00', $novaFatura->valor_total);
    }

    public function test_fatura_anulada_nao_deixa_o_projeto_por_hora_com_divida_fantasma(): void
    {
        $projeto = $this->projeto('hora');
        $fatura = $this->faturaEmitida($this->empresa->id, $this->cliente->id, 30000);
        $projeto->faturas()->attach($fatura->id, ['tipo' => 'avulso']);

        $this->notaCreditoEmitida($fatura, 30000);

        $this->assertSame(0.0, $projeto->valorDevido());
        $this->assertSame(0.0, $projeto->saldoDevedor());
        $this->assertFalse($projeto->financeiramenteQuitado(), 'Sem nada devido não há o que quitar.');
    }

    public function test_desconto_por_nota_de_credito_reduz_o_que_e_preciso_pagar_para_quitar(): void
    {
        $projeto = $this->projeto();
        $sinal = $this->faturaEmitida($this->empresa->id, $this->cliente->id, 45600, 40000);
        $saldo = $this->faturaEmitida($this->empresa->id, $this->cliente->id, 68400, 60000);
        $projeto->faturas()->attach($sinal->id, ['tipo' => 'sinal']);
        $projeto->faturas()->attach($saldo->id, ['tipo' => 'saldo_final']);

        // Desconto de 10.000 + IVA no saldo: o recibo do saldo só pode ir até 68.400 − 11.400 = 57.000
        // (é o teto do ReciboService), por isso o projeto tem de ficar quitado nesse valor.
        $this->notaCreditoEmitida($saldo, 11400, 10000);

        $this->assertSame(102600.0, $projeto->valorDevido());

        $projeto->recibos()->attach($this->reciboEmitido($sinal, 45600)->id);
        $projeto->recibos()->attach($this->reciboEmitido($saldo, 57000)->id);

        $this->assertSame(0.0, $projeto->saldoDevedor());
        $this->assertTrue($projeto->financeiramenteQuitado());
    }

    public function test_nota_de_debito_aumenta_o_devido_e_o_saldo_do_projeto(): void
    {
        $projeto = $this->projeto('hora');
        $fatura = $this->faturaEmitida($this->empresa->id, $this->cliente->id, 30000);
        $projeto->faturas()->attach($fatura->id, ['tipo' => 'avulso']);
        $this->notaDebitoEmitida($fatura, '5000.00');
        $this->reciboEmitido($fatura, '30000.00');

        $this->assertSame(35000.0, $projeto->valorTotalFaturado());
        $this->assertSame(31315.79, $projeto->valorTotalFaturadoSemIva());
        $this->assertSame(35000.0, $projeto->valorDevido());
        $this->assertSame(30000.0, $projeto->valorTotalRecebido());
        $situacao = $projeto->situacaoDasFaturas()->first();
        $this->assertSame(5000.0, $situacao->debitado);
        $this->assertSame(5000.0, $situacao->em_falta);
        $this->assertSame(5000.0, $projeto->saldoDevedor());
        $this->assertFalse($projeto->financeiramenteQuitado());
    }

    public function test_recibo_emitido_no_faturacao_sem_passar_pelo_estudio_tambem_quita(): void
    {
        $projeto = $this->concluirProjeto($this->projeto());
        $fatura = $this->faturacao->gerarFaturaSaldoFinal($projeto);

        app(ReciboService::class)->emitir($this->empresa->id, $this->cliente->id, $fatura->valor_total, 'transferencia', $fatura->id);

        $this->assertSame(114000.0, $projeto->valorTotalRecebido());
        $this->assertTrue($projeto->financeiramenteQuitado());
    }

    public function test_recibo_ligado_pelas_duas_vias_nao_conta_a_dobrar(): void
    {
        $projeto = $this->projeto('hora');
        $sessao = $this->sessaoConcluida(60, $projeto);
        $fatura = $this->faturacao->cobrarSessao($sessao);

        $recibo = $this->faturacao->registrarRecibo($projeto, $fatura, 'multicaixa', 'teste:faturacao-estudio-1', null, 'CC');

        $this->assertSame(5700.0, $projeto->valorTotalRecebido());
        $this->assertSame('5700.00', $recibo->valor);
    }

    public function test_pagamento_por_omissao_recebe_o_que_falta_depois_de_uma_nota_de_credito(): void
    {
        $projeto = $this->projeto('hora');
        $fatura = $this->faturaEmitida($this->empresa->id, $this->cliente->id, 30000);
        $projeto->faturas()->attach($fatura->id, ['tipo' => 'avulso']);
        $this->notaCreditoEmitida($fatura, 5000);

        $recibo = $this->faturacao->registrarRecibo($projeto, $fatura, 'multicaixa', 'teste:faturacao-estudio-2', null, 'CC');

        $this->assertSame('25000.00', $recibo->valor);
        $this->assertTrue($projeto->financeiramenteQuitado());
    }

    public function test_recibo_por_omissao_usa_saldo_central_apos_credito_e_recebimento_parcial(): void
    {
        $projeto = $this->projeto('hora');
        $fatura = $this->faturaEmitida($this->empresa->id, $this->cliente->id, 30000);
        $projeto->faturas()->attach($fatura->id, ['tipo' => 'avulso']);

        $this->notaCreditoEmitida($fatura, 5000);
        app(ReciboService::class)->emitir($this->empresa->id, $this->cliente->id, '10000.00', 'dinheiro', $fatura->id);

        // O saldo oficial da Faturação é 30.000 - 5.000 - 10.000 = 15.000.
        $recibo = $this->faturacao->registrarRecibo($projeto, $fatura, 'multicaixa', 'teste:faturacao-estudio-3', null, 'CC');

        $this->assertSame('15000.00', $recibo->valor);
        $this->assertSame(0, $projeto->saldoDaFaturaCentimos($fatura), 'O saldo por fatura deve vir do resumo central da Faturação.');
        $situacao = $projeto->situacaoDasFaturas()->first();
        $this->assertSame(0.0, $situacao->em_falta, 'O ecrã do Estúdio deve apresentar o mesmo saldo central.');
        $this->assertSame(0.0, $projeto->saldoDevedor());
        $this->assertTrue($projeto->financeiramenteQuitado());
    }

    public function test_projeto_cancelado_nao_pode_ser_faturado(): void
    {
        $projeto = $this->concluirProjeto($this->projeto('pacote'));
        $projeto->update(['estado' => 'cancelado']);

        $this->expectException(\InvalidArgumentException::class);

        $this->faturacao->gerarFaturaSaldoFinal($projeto);
    }

    public function test_sessao_cobrada_ao_cêntimo_e_nao_a_milesimos_de_hora(): void
    {
        // 20 minutos a 5.000 Kz/h = 1.666,67 (antes: 0,333 h × 5.000 = 1.665,00).
        $sessao = $this->sessaoConcluida(20);

        $fatura = $this->faturacao->cobrarSessao($sessao);

        $this->assertSame('1666.67', $fatura->valor_sem_iva);
        $this->assertSame($fatura->id, $sessao->fresh()->fatura_id);
    }

    public function test_cupao_de_aniversario_aplica_se_ao_total_exato_da_sessao(): void
    {
        $cupom = CupomDesconto::create([
            'empresa_id' => $this->empresa->id,
            'cliente_id' => $this->cliente->id,
            'codigo' => 'ANIV-TESTE1',
            'percentual_desconto' => 15,
            'motivo' => 'aniversario',
            'valido_ate' => now()->addDays(10),
        ]);

        // 1h20 a 5.000 Kz/h = 6.666,67; menos 15% (1.000,00) = 5.666,67.
        $fatura = $this->faturacao->cobrarSessao($this->sessaoConcluida(80));

        $this->assertSame('5666.67', $fatura->valor_sem_iva);
        $this->assertNotNull($cupom->fresh()->usado_em);
        $this->assertStringContainsString('ANIV-TESTE1', $fatura->linhas->first()->descricao);
    }

    public function test_sessao_de_projeto_por_pacote_apagado_nao_e_faturada_a_hora(): void
    {
        $projeto = $this->projeto();
        $sessao = $this->sessaoConcluida(60, $projeto);
        $projeto->delete();

        $this->assertNull($this->faturacao->cobrarSessao($sessao->fresh()));
    }

    public function test_sessao_por_hora_liga_a_fatura_ao_projeto(): void
    {
        $projeto = $this->projeto('hora');
        $sessao = $this->sessaoConcluida(60, $projeto);

        $fatura = $this->faturacao->cobrarSessao($sessao);

        $this->assertSame('5000.00', $fatura->valor_sem_iva);
        $this->assertSame('SG', $fatura->linhas()->firstOrFail()->operation_type);
        $this->assertSame(5700.0, $projeto->valorTotalFaturado());
        $this->assertNull($this->faturacao->cobrarSessao($sessao->fresh()), 'Segunda cobrança da mesma sessão não emite outra fatura.');
    }

    public function test_base_de_dados_impede_associar_fatura_de_outra_empresa_ao_projeto(): void
    {
        $projeto = $this->projeto();

        $outraEmpresa = Empresa::create(['nome_comercial' => 'Outro Estúdio', 'nif' => '400000032']);

        // A criação de modelos tenant-aware respeita o TenantManager ativo.
        // Sem trocar explicitamente o contexto, forceFill() não contorna o
        // evento creating de BelongsToTenant e o fixture ficaria na empresa A.
        $faturaAlheia = app(TenantManager::class)->semTenant(function () use ($outraEmpresa) {
            $outroCliente = Cliente::create([
                'empresa_id' => $outraEmpresa->id,
                'nome' => 'Outro Artista',
            ]);

            return $this->faturaEmitida($outraEmpresa->id, $outroCliente->id, 1140);
        });

        $this->assertSame((int) $this->empresa->id, (int) $projeto->empresa_id);
        $this->assertSame((int) $outraEmpresa->id, (int) $faturaAlheia->empresa_id);

        $this->expectException(QueryException::class);

        DB::table('projeto_musical_fatura')->insert([
            'projeto_musical_id' => $projeto->id,
            'fatura_id' => $faturaAlheia->id,
            'tipo' => 'avulso',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_base_de_dados_impede_associar_recibo_de_outra_empresa_ao_projeto(): void
    {
        $projeto = $this->projeto();
        $reciboAlheio = $this->reciboDeOutraEmpresa($projeto);

        $this->assertNotSame((int) $projeto->empresa_id, (int) $reciboAlheio->empresa_id);

        $this->expectException(QueryException::class);

        DB::table('projeto_musical_recibo')->insert([
            'projeto_musical_id' => $projeto->id,
            'recibo_id' => $reciboAlheio->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_base_de_dados_impede_actualizar_vinculo_para_recibo_de_outra_empresa(): void
    {
        $projeto = $this->projeto();
        $fatura = $this->faturaEmitida($this->empresa->id, $this->cliente->id, 1140);
        $recibo = $this->reciboEmitido($fatura, '1140.00');
        $projeto->recibos()->attach($recibo->id);

        $reciboAlheio = $this->reciboDeOutraEmpresa($projeto);

        $this->expectException(QueryException::class);

        DB::table('projeto_musical_recibo')
            ->where('projeto_musical_id', $projeto->id)
            ->where('recibo_id', $recibo->id)
            ->update(['recibo_id' => $reciboAlheio->id]);
    }

    public function test_base_de_dados_impede_mudar_empresa_do_projeto_com_fatura_ou_recibo_vinculado(): void
    {
        $projeto = $this->projeto();
        $fatura = $this->faturaEmitida($this->empresa->id, $this->cliente->id, 1140);
        $recibo = $this->reciboEmitido($fatura, '1140.00');
        $projeto->faturas()->attach($fatura->id, ['tipo' => 'avulso']);
        $projeto->recibos()->attach($recibo->id);

        $outraEmpresa = Empresa::create(['nome_comercial' => 'Empresa destino projecto', 'nif' => '400000041']);

        $this->expectException(QueryException::class);

        DB::table('projetos_musicais')
            ->where('id', $projeto->id)
            ->update(['empresa_id' => $outraEmpresa->id]);
    }

    public function test_base_de_dados_impede_mudar_empresa_da_fatura_ligada_a_projeto_de_outra_empresa(): void
    {
        $projeto = $this->projeto();
        $fatura = $this->faturaEmitida($this->empresa->id, $this->cliente->id, 1140);
        $projeto->faturas()->attach($fatura->id, ['tipo' => 'avulso']);
        $outraEmpresa = Empresa::create(['nome_comercial' => 'Empresa destino factura', 'nif' => '400000042']);

        $this->expectException(QueryException::class);

        DB::table('faturas')
            ->where('id', $fatura->id)
            ->update(['empresa_id' => $outraEmpresa->id]);
    }

    public function test_base_de_dados_impede_mudar_empresa_do_recibo_ligado_a_projeto_de_outra_empresa(): void
    {
        $projeto = $this->projeto();
        $fatura = $this->faturaEmitida($this->empresa->id, $this->cliente->id, 1140);
        $recibo = $this->reciboEmitido($fatura, '1140.00');
        $projeto->recibos()->attach($recibo->id);
        $outraEmpresa = Empresa::create(['nome_comercial' => 'Empresa destino recibo', 'nif' => '400000043']);

        $this->expectException(QueryException::class);

        DB::table('recibos')
            ->where('id', $recibo->id)
            ->update(['empresa_id' => $outraEmpresa->id]);
    }

    public function test_migracao_recupera_criacao_parcial_dos_triggers_mysql(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('A recuperação de DDL parcial é validada no job MySQL.');
        }

        DB::unprepared('DROP TRIGGER IF EXISTS projeto_musical_recibo_mesma_empresa_update');

        $migracao = require base_path('Modules/EstudioMusica/database/migrations/2026_12_13_000002_proteger_vinculo_recibo_projeto_tenant.php');
        $migracao->up();

        $triggers = DB::selectOne(
            'SELECT COUNT(*) AS total FROM information_schema.TRIGGERS
             WHERE TRIGGER_SCHEMA = DATABASE()
               AND TRIGGER_NAME IN (?, ?)',
            [
                'projeto_musical_recibo_mesma_empresa_insert',
                'projeto_musical_recibo_mesma_empresa_update',
            ],
        );

        $this->assertSame(2, (int) $triggers->total);
    }

    public function test_abatimento_de_adiantamento_fica_bloqueado_sem_homologacao(): void
    {
        // Com a AGT ativa, a chave genérica de testes não é aceite: instalar a chave por NIF.
        $this->prepararChaveFiscalDaEmpresa($this->empresa);

        config([
            'faturacao.agt.ativo' => false,
            'faturacao.agt.abatimentos_homologados' => false,
            'faturacao.agt.estabelecimento_padrao' => 'SEDE',
        ]);

        // O teste verifica o bloqueio de homologação do abatimento, não a comunicação de criação de séries.
        foreach (['FA', 'FT'] as $tipo) {
            Serie::create([
                'empresa_id' => $this->empresa->id,
                'tipo_documento' => $tipo,
                'ano' => now()->year,
                'prefixo' => 'TESTE-'.$tipo,
                'ultimo_numero' => 0,
                'agt_codigo' => 'TESTE-'.$tipo,
                'estabelecimento' => 'SEDE',
                'contingencia' => 'N',
                'quantidade_autorizada' => 100,
                'ultimo_numero_autorizado' => 100,
                'agt_criada_em' => now(),
            ]);
        }

        $produto = $this->produtoServico('EST-FA-FT');
        $gateway = app(FaturacaoGateway::class);

        $fa = $gateway->emitirFatura($gateway->criarRascunhoAdiantamento(
            $this->empresa,
            $this->cliente,
            [[
                'produto_id' => $produto->id,
                'descricao' => 'Adiantamento do pacote',
                'quantidade' => 1,
                'preco_unitario' => '40000.00',
                'taxa_iva' => '14',
                'operation_type' => 'SG',
                'tax_point_date' => now()->toDateString(),
            ]],
        ));
        $ft = $gateway->emitirFatura($gateway->criarRascunho(
            $this->empresa,
            $this->cliente,
            [[
                'produto_id' => $produto->id,
                'descricao' => 'Pacote completo',
                'quantidade' => 1,
                'preco_unitario' => '100000.00',
                'taxa_iva' => '14',
                'operation_type' => 'SG',
                'tax_point_date' => now()->toDateString(),
            ]],
        ));

        // Activar a guarda apenas no instante testado: emitir os documentos é local.
        config(['faturacao.agt.ativo' => true]);

        $this->expectException(\DomainException::class);
        $gateway->abaterAdiantamento($this->empresa->id, $fa->id, $ft->id, '45600.00', 'estudio-fa-ft-0001');
    }

    public function test_sinal_nao_e_emitido_como_ft_mesmo_com_agt_desactivada(): void
    {
        config(['faturacao.agt.ativo' => false]);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('FA');

        $this->faturacao->gerarFaturaSinal($this->projeto());
    }

    public function test_migracao_recupera_criacao_parcial_dos_triggers_de_vinculos_fiscais_mysql(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('A recuperação dos triggers fiscais é validada no job MySQL.');
        }

        DB::unprepared('DROP TRIGGER IF EXISTS recibo_empresa_vinculo_projeto_update');

        $migracao = require base_path('Modules/EstudioMusica/database/migrations/2026_12_13_000003_proteger_empresa_em_vinculos_fiscais_projeto.php');
        $migracao->up();

        $triggers = DB::selectOne(
            'SELECT COUNT(*) AS total FROM information_schema.TRIGGERS
             WHERE TRIGGER_SCHEMA = DATABASE()
               AND TRIGGER_NAME IN (?, ?, ?)',
            [
                'projeto_musical_empresa_vinculos_fiscais_update',
                'fatura_empresa_vinculo_projeto_update',
                'recibo_empresa_vinculo_projeto_update',
            ],
        );

        $this->assertSame(3, (int) $triggers->total);
    }
}
