<?php

namespace Modules\Faturacao\Tests\Feature;

use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Empresa;
use Modules\Faturacao\Models\Cliente;
use Modules\Faturacao\Models\Fatura;
use Modules\Faturacao\Models\Recibo;
use Modules\Faturacao\Services\FaturaService;
use Modules\Faturacao\Services\ReciboService;
use Modules\Faturacao\Services\SafTExportService;
use Modules\Faturacao\Services\AuditarSnapshotsFiscais;
use Modules\Faturacao\Services\SafTPreValidacao;
use Tests\TestCase;

/** SAF-T: períodos com recibos são bloqueados até concluir o mapeamento de Payments. */
class SafTRecibosTest extends TestCase
{
    use RefreshDatabase;

    protected Empresa $empresa;

    protected Cliente $cliente;

    protected string $tmp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmp = sys_get_temp_dir().'/saft-rec-'.uniqid();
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
            'faturacao.chave_privada_path' => $this->tmp.'/chave.pem',
            'faturacao.chaves_dir' => $this->tmp,
            'faturacao.agt.ativo' => false,
            'faturacao.taxas_iva_permitidas' => [14.0, 0.0],
            'faturacao.saft_source_id' => 'Teste',
            'faturacao.saft_product_id' => 'Saas1/Produtor de Testes',
            'faturacao.saft_product_company_tax_id' => '5001636863',
            'faturacao.saft_software_validation_number' => '0',
        ]);

        $this->empresa = Empresa::create([
            'nome_comercial' => 'Loja SAFT',
            'nif' => '5001636863',
            'numero_registo_comercial' => 'RC-5001636863',
            'morada' => 'Rua de Teste, 1',
            'municipio' => 'Luanda',
            'provincia' => 'Luanda',
            'configuracoes' => ['faturacao' => [
                'saft_tax_entity' => '1',
                'saft_autofaturacao' => false,
                'saft_iva_caixa' => false,
                'saft_faturacao_terceiros' => false,
                'saft_retencao_iva_terceiros' => false,
            ]],
        ]);
        file_put_contents($this->tmp.'/'.$this->empresa->nif.'.pem', $pem);
        $this->cliente = Cliente::create([
            'empresa_id' => $this->empresa->id,
            'nome' => 'Cliente',
            'nif' => null,
            'pais' => 'AO',
            'morada' => 'Luanda',
            'morada_detalhe' => 'Rua de Teste, 1',
            'morada_cidade' => 'Luanda',
            'morada_provincia' => 'Luanda',
            'saft_self_billing_indicator' => false,
        ]);
    }

    protected function faturaEmitida(): Fatura
    {
        $servico = app(FaturaService::class);
        $produto = \Modules\Faturacao\Models\Produto::create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'SERV-REC-'.uniqid(),
            'nome' => 'Serviço',
            'unidade' => 'UN',
            'preco_unitario' => '1000.00',
            'taxa_iva' => '14',
            'ativo' => true,
            'controla_stock' => false,
            'saft_product_type' => 'S',
            'saft_product_number_code' => 'SERV-REC-'.uniqid(),
        ]);
        $rascunho = $servico->criarRascunho($this->empresa, $this->cliente, [[
            'produto_id' => $produto->id,
            'descricao' => 'Serviço',
            'quantidade' => 1,
            'preco_unitario' => '1000.00',
            'taxa_iva' => 14,
            'tax_point_date' => now()->toDateString(),
        ]]);
        $servico->emitir($rascunho);

        return Fatura::withoutGlobalScopes()->findOrFail($rascunho->id);
    }

    protected function recibo(Fatura $fatura, string $valor): Recibo
    {
        return app(ReciboService::class)->emitir($this->empresa->id, $this->cliente->id, $valor, 'transferencia', $fatura->id);
    }

    /** Simula dados corrompidos: tira os triggers de imutabilidade de `recibos` (só SQLite em memória, descartada no fim do teste). */
    protected function removerProtecoes(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Teste de dados corrompidos só corre em SQLite.');
        }

        foreach (DB::select("select name from sqlite_master where type = 'trigger' and tbl_name = 'recibos'") as $t) {
            DB::statement('DROP TRIGGER IF EXISTS "'.$t->name.'"');
        }
    }

    public function test_exportador_bloqueia_periodo_com_recibos_ate_payments_ficar_completo(): void
    {
        $fatura = $this->faturaEmitida();
        $this->recibo($fatura, '500.00');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('O período contém recibos');
        app(SafTExportService::class)->gerar($this->empresa, now()->startOfYear(), now()->endOfYear());
    }

    public function test_pre_validacao_bloqueia_recibos_ate_payments_ficar_completo(): void
    {
        $fatura = $this->faturaEmitida();
        $this->recibo($fatura, '300.00');
        $this->recibo($fatura, '200.00');

        $erros = app(SafTPreValidacao::class)->validar($this->empresa, now()->startOfYear(), now()->endOfYear());

        $this->assertNotEmpty(array_filter($erros, fn ($e) => str_contains($e, 'serializador SAF-T de Payments')));
    }

    public function test_pre_validacao_deteta_lacuna_na_numeracao_dos_recibos(): void
    {
        $fatura = $this->faturaEmitida();
        $this->recibo($fatura, '100.00');
        $this->recibo($fatura, '100.00');
        $this->recibo($fatura, '100.00');

        $this->removerProtecoes();
        DB::table('recibos')->where('empresa_id', $this->empresa->id)->where('numero_sequencial', 2)->delete();

        $erros = app(SafTPreValidacao::class)->validar($this->empresa, now()->startOfYear(), now()->endOfYear());

        $this->assertNotEmpty(array_filter($erros, fn ($e) => str_contains($e, 'Lacuna na numeração')));
    }

    public function test_pre_validacao_deteta_recibos_acima_do_total_da_fatura(): void
    {
        $fatura = $this->faturaEmitida();
        $recibo = $this->recibo($fatura, '500.00');

        $this->removerProtecoes();
        DB::table('recibos')->where('id', $recibo->id)->update(['valor' => '5000.00']);

        $erros = app(SafTPreValidacao::class)->validar($this->empresa, now()->startOfYear(), now()->endOfYear());

        $this->assertNotEmpty(array_filter($erros, fn ($e) => str_contains($e, 'excede o total da fatura')));
    }
    public function test_pre_validacao_deteta_data_de_pagamento_ausente_ou_divergente(): void
    {
        $fatura = $this->faturaEmitida();
        $recibo = $this->recibo($fatura, '100.00');

        $this->removerProtecoes();
        DB::table('recibos')->where('id', $recibo->id)->update(['data_pagamento' => null]);

        $erros = app(SafTPreValidacao::class)->validar($this->empresa, now()->startOfYear(), now()->endOfYear());

        $this->assertNotEmpty(array_filter(
            $erros,
            fn ($erro) => str_contains($erro, 'data efectiva de pagamento ausente ou divergente'),
        ));
    }

    public function test_snapshot_do_recibo_conserva_data_do_pagamento(): void
    {
        $fatura = $this->faturaEmitida();
        $recibo = $this->recibo($fatura, '100.00');

        $this->assertSame('TB', $recibo->saft_payment_mechanism);
        $this->assertSame('TB', $recibo->snapshot_fiscal['documento']['saft_payment_mechanism'] ?? null);

        $this->assertSame(
            $recibo->data_pagamento->format('Y-m-d'),
            $recibo->snapshot_fiscal['documento']['data_pagamento'] ?? null,
        );
        $this->assertSame($recibo->data_emissao->format('Y-m-d'), $recibo->data_pagamento->format('Y-m-d'));

        $configuracao = $recibo->snapshot_fiscal['configuracao_fiscal'] ?? [];

        $this->assertSame('P', $configuracao['source_payment'] ?? null);
        $this->assertSame('NU', $configuracao['saft_meios_pagamento']['dinheiro'] ?? null);
        $this->assertSame('TB', $configuracao['saft_meios_pagamento']['transferencia'] ?? null);
        $this->assertSame('OU', $configuracao['saft_meios_pagamento']['outro'] ?? null);
        $this->assertArrayNotHasKey('multicaixa', $configuracao['saft_meios_pagamento'] ?? []);
    }

    public function test_snapshot_conserva_mecanismo_especifico_do_multicaixa(): void
    {
        $fatura = $this->faturaEmitida();
        $recibo = app(ReciboService::class)->emitir(
            $this->empresa->id,
            $this->cliente->id,
            '100.00',
            'multicaixa',
            $fatura->id,
            'CD',
        );

        $this->assertSame('CD', $recibo->saft_payment_mechanism);
        $this->assertSame('CD', $recibo->snapshot_fiscal['documento']['saft_payment_mechanism'] ?? null);
    }

    public function test_servico_recusa_mecanismo_multicaixa_incompativel(): void
    {
        $fatura = $this->faturaEmitida();

        $this->expectException(\InvalidArgumentException::class);

        app(ReciboService::class)->emitir(
            $this->empresa->id,
            $this->cliente->id,
            '100.00',
            'transferencia',
            $fatura->id,
            'CD',
        );
    }

    public function test_pre_validacao_bloqueia_multicaixa_sem_mecanismo_especifico(): void
    {
        $fatura = $this->faturaEmitida();
        app(ReciboService::class)->emitir(
            $this->empresa->id,
            $this->cliente->id,
            '100.00',
            'multicaixa',
            $fatura->id,
        );

        $erros = app(SafTPreValidacao::class)->validar($this->empresa, now()->startOfYear(), now()->endOfYear());

        $this->assertNotEmpty(array_filter(
            $erros,
            fn ($erro) => str_contains($erro, 'pagamento Multicaixa sem mecanismo SAF-T específico'),
        ));
    }

    public function test_pre_validacao_confirma_mecanismo_multicaixa_congelado(): void
    {
        $fatura = $this->faturaEmitida();
        app(ReciboService::class)->emitir(
            $this->empresa->id,
            $this->cliente->id,
            '100.00',
            'multicaixa',
            $fatura->id,
            'MB',
        );

        $erros = app(SafTPreValidacao::class)->validar($this->empresa, now()->startOfYear(), now()->endOfYear());

        $this->assertEmpty(array_filter(
            $erros,
            fn ($erro) => str_contains($erro, 'pagamento Multicaixa sem mecanismo SAF-T específico'),
        ));
    }

    public function test_pre_validacao_detecta_mecanismo_actual_divergente_do_snapshot(): void
    {
        $fatura = $this->faturaEmitida();
        $recibo = app(ReciboService::class)->emitir(
            $this->empresa->id,
            $this->cliente->id,
            '100.00',
            'multicaixa',
            $fatura->id,
            'MB',
        );

        $this->removerProtecoes();
        DB::table('recibos')->where('id', $recibo->id)->update(['saft_payment_mechanism' => 'CD']);

        $erros = app(SafTPreValidacao::class)->validar($this->empresa, now()->startOfYear(), now()->endOfYear());

        $this->assertNotEmpty(array_filter(
            $erros,
            fn ($erro) => str_contains($erro, 'mecanismo de pagamento SAF-T diverge do snapshot fiscal'),
        ));
    }

    public function test_mapeamentos_dos_meios_nao_multicaixa_sao_congelados_no_recibo(): void
    {
        foreach ([
            ['transferencia', 'TB'],
            ['outro', 'OU'],
        ] as [$meio, $codigo]) {
            $fatura = $this->faturaEmitida();
            $recibo = app(ReciboService::class)->emitir(
                $this->empresa->id,
                $this->cliente->id,
                '100.00',
                $meio,
                $fatura->id,
            );

            $this->assertSame($codigo, $recibo->saft_payment_mechanism);
            $this->assertSame($codigo, $recibo->snapshot_fiscal['documento']['saft_payment_mechanism'] ?? null);
        }
    }

    public function test_pre_validacao_aceita_mecanismo_congelado_de_meio_nao_multicaixa(): void
    {
        $fatura = $this->faturaEmitida();
        $recibo = $this->recibo($fatura, '100.00');

        $erros = app(SafTPreValidacao::class)->validar($this->empresa, now()->startOfYear(), now()->endOfYear());

        $this->assertSame('TB', $recibo->saft_payment_mechanism);
        $this->assertEmpty(array_filter(
            $erros,
            fn ($erro) => str_contains($erro, 'meio de pagamento sem mapeamento SAF-T válido e congelado'),
        ));
    }

    public function test_dinheiro_congela_codigo_nu_no_recibo(): void
    {
        $fatura = $this->faturaEmitida();
        $recibo = app(ReciboService::class)->emitir(
            $this->empresa->id,
            $this->cliente->id,
            '100.00',
            'dinheiro',
            $fatura->id,
        );

        $this->assertSame('NU', $recibo->saft_payment_mechanism);
        $this->assertSame('NU', $recibo->snapshot_fiscal['documento']['saft_payment_mechanism'] ?? null);
    }

    public function test_pre_validacao_detecta_source_payment_incompativel_no_snapshot(): void
    {
        $fatura = $this->faturaEmitida();
        $recibo = $this->recibo($fatura, '100.00');
        $snapshot = $recibo->snapshot_fiscal;
        $snapshot['configuracao_fiscal']['source_payment'] = 'I';

        $this->removerProtecoes();
        DB::table('recibos')->where('id', $recibo->id)->update([
            'snapshot_fiscal' => json_encode($snapshot, JSON_THROW_ON_ERROR),
        ]);

        $erros = app(SafTPreValidacao::class)->validar($this->empresa, now()->startOfYear(), now()->endOfYear());

        $this->assertNotEmpty(array_filter(
            $erros,
            fn ($erro) => str_contains($erro, 'SourcePayment do recibo ausente ou incompatível'),
        ));
    }

    public function test_auditoria_de_snapshot_detecta_divergencias_de_data_mecanismo_e_alocacoes(): void
    {
        $fatura = $this->faturaEmitida();
        $recibo = $this->recibo($fatura, '100.00');
        $snapshot = $recibo->snapshot_fiscal;

        $snapshot['documento']['data_pagamento'] = '2026-01-01';
        $snapshot['documento']['saft_payment_mechanism'] = 'NU';
        $snapshot['documento']['alocacoes_fiscais'] = [['linha' => 'adulterada']];

        $problemas = app(AuditarSnapshotsFiscais::class)->validarSnapshot(
            $snapshot,
            'recibo',
            (int) $this->empresa->id,
            (int) $this->cliente->id,
            $recibo,
        );

        $this->assertNotEmpty(array_filter($problemas, fn ($p) => str_contains($p, 'data_pagamento')));
        $this->assertNotEmpty(array_filter($problemas, fn ($p) => str_contains($p, 'saft_payment_mechanism')));
        $this->assertNotEmpty(array_filter($problemas, fn ($p) => str_contains($p, 'alocações fiscais')));
    }

    public function test_auditoria_de_snapshot_exige_campos_temporais_e_fiscais_de_payments(): void
    {
        $fatura = $this->faturaEmitida();
        $recibo = $this->recibo($fatura, '100.00');
        $snapshot = $recibo->snapshot_fiscal;
        unset(
            $snapshot['documento']['data_pagamento'],
            $snapshot['documento']['saft_payment_mechanism'],
            $snapshot['documento']['alocacoes_fiscais'],
        );

        $problemas = app(AuditarSnapshotsFiscais::class)->validarSnapshot(
            $snapshot,
            'recibo',
            (int) $this->empresa->id,
            (int) $this->cliente->id,
            $recibo,
        );

        $this->assertNotEmpty(array_filter($problemas, fn ($p) => str_contains($p, 'data_pagamento')));
        $this->assertNotEmpty(array_filter($problemas, fn ($p) => str_contains($p, 'saft_payment_mechanism')));
        $this->assertNotEmpty(array_filter($problemas, fn ($p) => str_contains($p, 'alocacoes_fiscais')));
    }

    public function test_aloca_base_iva_e_total_por_linha_com_taxas_diferentes_em_recibos_parciais(): void
    {
        $produto = \Modules\Faturacao\Models\Produto::create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'SERV-MULTI-'.uniqid(),
            'nome' => 'Serviço com taxa diferente',
            'unidade' => 'UN',
            'preco_unitario' => '1000.00',
            'taxa_iva' => '14',
            'ativo' => true,
            'controla_stock' => false,
            'saft_product_type' => 'S',
            'saft_product_number_code' => 'SERV-MULTI-'.uniqid(),
        ]);

        $servico = app(FaturaService::class);
        $rascunho = $servico->criarRascunho($this->empresa, $this->cliente, [
            [
                'produto_id' => $produto->id,
                'descricao' => 'Serviço tributado',
                'quantidade' => 1,
                'preco_unitario' => '1000.00',
                'taxa_iva' => 14,
                'tax_point_date' => now()->toDateString(),
            ],
            [
                'produto_id' => $produto->id,
                'descricao' => 'Serviço não sujeito',
                'quantidade' => 1,
                'preco_unitario' => '500.00',
                'taxa_iva' => 0,
                'tax_point_date' => now()->toDateString(),
            ],
        ]);
        $servico->emitir($rascunho);
        $fatura = Fatura::withoutGlobalScopes()->findOrFail($rascunho->id);

        config(['faturacao.agt.ativo' => true]);

        $primeiro = $this->recibo($fatura, '820.00');
        $segundo = $this->recibo($fatura, '820.00');

        $alocacoes = $primeiro->alocacoes_fiscais;
        $this->assertCount(2, $alocacoes);
        $this->assertSame(50000, $alocacoes[0]['valor_sem_iva_centimos']);
        $this->assertSame(7000, $alocacoes[0]['valor_iva_centimos']);
        $this->assertSame(57000, $alocacoes[0]['valor_total_centimos']);
        $this->assertSame(25000, $alocacoes[1]['valor_sem_iva_centimos']);
        $this->assertSame(0, $alocacoes[1]['valor_iva_centimos']);
        $this->assertSame(25000, $alocacoes[1]['valor_total_centimos']);

        $this->assertSame(75000, array_sum(array_column($alocacoes, 'valor_sem_iva_centimos')));
        $this->assertSame(7000, array_sum(array_column($alocacoes, 'valor_iva_centimos')));
        $this->assertSame(82000, array_sum(array_column($alocacoes, 'valor_total_centimos')));
        $this->assertSame(7000, array_sum(array_column($segundo->alocacoes_fiscais, 'valor_iva_centimos')));
        $this->assertSame(164000, array_sum(array_column($segundo->alocacoes_fiscais, 'valor_total_centimos'))
            + array_sum(array_column($primeiro->alocacoes_fiscais, 'valor_total_centimos')));
    }

    public function test_pre_validacao_bloqueia_alocacoes_que_nao_reconciliam_com_o_recibo(): void
    {
        $fatura = $this->faturaEmitida();
        $recibo = $this->recibo($fatura, '100.00');
        $this->removerProtecoes();

        $alocacoes = [[
            'lineNo' => 1,
            'sourceDocumentNo' => (string) $fatura->numero_documento,
            'sourceDocumentDate' => $fatura->data_emissao->format('Y-m-d'),
            'valor_sem_iva_centimos' => 8771,
            'valor_iva_centimos' => 1228,
            'valor_total_centimos' => 9999,
        ]];
        $snapshot = $recibo->snapshot_fiscal;
        $snapshot['documento']['alocacoes_fiscais'] = $alocacoes;

        DB::table('recibos')->where('id', $recibo->id)->update([
            'alocacoes_fiscais' => json_encode($alocacoes, JSON_THROW_ON_ERROR),
            'snapshot_fiscal' => json_encode($snapshot, JSON_THROW_ON_ERROR),
        ]);

        $erros = app(SafTPreValidacao::class)->validar($this->empresa, now()->startOfYear(), now()->endOfYear());

        $this->assertNotEmpty(array_filter(
            $erros,
            fn ($erro) => str_contains($erro, 'soma de base, IVA e bruto das alocações'),
        ));
    }

    public function test_pre_validacao_detecta_excesso_acumulado_na_mesma_linha_fiscal(): void
    {
        $produto = \\Modules\\Faturacao\\Models\\Produto::create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'SERV-ACUM-'.uniqid(),
            'nome' => 'Serviço para teste acumulado',
            'unidade' => 'UN',
            'preco_unitario' => '1000.00',
            'taxa_iva' => '14',
            'ativo' => true,
            'controla_stock' => false,
            'saft_product_type' => 'S',
            'saft_product_number_code' => 'SERV-ACUM-'.uniqid(),
        ]);
        $servico = app(FaturaService::class);
        $rascunho = $servico->criarRascunho($this->empresa, $this->cliente, [
            ['produto_id' => $produto->id, 'descricao' => 'Linha tributada', 'quantidade' => 1, 'preco_unitario' => '1000.00', 'taxa_iva' => 14, 'tax_point_date' => now()->toDateString()],
            ['produto_id' => $produto->id, 'descricao' => 'Linha sem IVA', 'quantidade' => 1, 'preco_unitario' => '500.00', 'taxa_iva' => 0, 'tax_point_date' => now()->toDateString()],
        ]);
        $servico->emitir($rascunho);
        $fatura = Fatura::withoutGlobalScopes()->findOrFail($rascunho->id);
        $primeiro = $this->recibo($fatura, '820.00');
        $segundo = $this->recibo($fatura, '820.00');
        $this->removerProtecoes();

        foreach ([$primeiro, $segundo] as $recibo) {
            $alocacoes = [
                [
                    'lineNo' => 1,
                    'sourceDocumentNo' => (string) $fatura->numero_documento,
                    'sourceDocumentDate' => $fatura->data_emissao->format('Y-m-d'),
                    'valor_sem_iva_centimos' => 71929,
                    'valor_iva_centimos' => 10071,
                    'valor_total_centimos' => 82000,
                ],
                [
                    'lineNo' => 2,
                    'sourceDocumentNo' => (string) $fatura->numero_documento,
                    'sourceDocumentDate' => $fatura->data_emissao->format('Y-m-d'),
                    'valor_sem_iva_centimos' => 0,
                    'valor_iva_centimos' => 0,
                    'valor_total_centimos' => 0,
                ],
            ];
            $snapshot = $recibo->snapshot_fiscal;
            $snapshot['documento']['alocacoes_fiscais'] = $alocacoes;
            DB::table('recibos')->where('id', $recibo->id)->update([
                'alocacoes_fiscais' => json_encode($alocacoes, JSON_THROW_ON_ERROR),
                'snapshot_fiscal' => json_encode($snapshot, JSON_THROW_ON_ERROR),
            ]);
        }

        $erros = app(SafTPreValidacao::class)->validar($this->empresa, now()->startOfYear(), now()->endOfYear());

        $this->assertNotEmpty(array_filter(
            $erros,
            fn ($erro) => str_contains($erro, 'excede o saldo fiscal da linha 1'),
        ));
    }

}
