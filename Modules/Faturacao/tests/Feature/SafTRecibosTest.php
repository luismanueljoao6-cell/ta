<?php

namespace Modules\Faturacao\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Modules\Core\Models\Empresa;
use Modules\Faturacao\Models\Cliente;
use Modules\Faturacao\Models\Fatura;
use Modules\Faturacao\Models\Produto;
use Modules\Faturacao\Models\Recibo;
use Modules\Faturacao\Models\Serie;
use Modules\Faturacao\Services\AuditarSnapshotsFiscais;
use Modules\Faturacao\Services\FaturaService;
use Modules\Faturacao\Services\ReciboService;
use Modules\Faturacao\Services\SafTExportService;
use Modules\Faturacao\Services\SafTPreValidacao;
use Modules\Faturacao\Services\SafTValidadorXsd;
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

        // Estes testes validam snapshots e pré-validação; não executam submissões AGT.
        Queue::fake();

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

        $recursoSoftware = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($recursoSoftware, $pemSoftware);
        file_put_contents($this->tmp.'/chave-software.pem', $pemSoftware);

        config([
            'faturacao.chave_privada_path' => $this->tmp.'/chave.pem',
            'faturacao.agt.software.chave_privada_path' => $this->tmp.'/chave-software.pem',
            'faturacao.chaves_dir' => $this->tmp,
            'faturacao.agt.ativo' => false,
            'faturacao.taxas_iva_permitidas' => [14.0, 0.0],
            'faturacao.saft_source_id' => 'Teste',
            'faturacao.saft_xsd_path' => base_path('Modules/Faturacao/resources/xsd/SAFTAO1.01_01.xsd'),
            'faturacao.saft_product_id' => 'Saas1/Produtor de Testes',
            'faturacao.saft_product_company_tax_id' => '5001636863',
            'faturacao.saft_software_validation_number' => '0',
            'faturacao.agt.software.signature_version' => 1,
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
        $produto = Produto::create([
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

    /**
     * Emite um RG com uma série AGT local autorizada, sem depender de chamadas HTTP.
     */
    protected function reciboRegularizacao(Fatura $fatura, string $valor): Recibo
    {
        $estabelecimento = 'SEDE';
        $codigoSerie = 'TESTE-RG-'.uniqid();

        config([
            'faturacao.agt.ativo' => true,
            'faturacao.agt.estabelecimento_padrao' => $estabelecimento,
            'faturacao.agt.rg_alocacao_homologada' => true,
        ]);

        Serie::create([
            'empresa_id' => $this->empresa->id,
            'tipo_documento' => 'RG',
            'ano' => now()->year,
            'prefixo' => $codigoSerie,
            'ultimo_numero' => 0,
            'agt_codigo' => $codigoSerie,
            'estabelecimento' => $estabelecimento,
            'contingencia' => 'N',
            'quantidade_autorizada' => 9999,
            'ultimo_numero_autorizado' => 9999,
            'agt_criada_em' => now(),
            'estado_agt' => 'U',
            'metodo_faturacao_agt' => 'FESF',
            'agt_sincronizada_em' => now(),
        ]);

        return app(ReciboService::class)->emitirRegularizacao(
            $this->empresa->id,
            $this->cliente->id,
            $valor,
            'transferencia',
            $fatura->id,
        );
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

    public function test_jws_nao_e_publicado_como_hash_saft_quando_xsd_rejeita_o_comprimento(): void
    {
        $fatura = $this->faturaEmitida();

        $this->assertGreaterThan(172, mb_strlen((string) $fatura->hash));

        $xml = app(SafTExportService::class)->gerar($this->empresa, now()->startOfYear(), now()->endOfYear());
        $erros = app(SafTValidadorXsd::class)->validar($xml);

        $this->assertNotEmpty($erros);
        $this->assertNotEmpty(array_filter($erros, fn ($erro) => str_contains($erro, 'Hash')));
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

    public function test_pre_validacao_deteta_payment_ref_no_incompativel_com_tipo_e_sequencial(): void
    {
        $fatura = $this->faturaEmitida();
        $recibo = $this->recibo($fatura, '100.00');

        $this->removerProtecoes();
        DB::table('recibos')->where('id', $recibo->id)->update([
            'numero_documento' => 'RG A2026/99',
        ]);

        $erros = app(SafTPreValidacao::class)->validar($this->empresa, now()->startOfYear(), now()->endOfYear());

        $this->assertNotEmpty(array_filter(
            $erros,
            fn ($erro) => str_contains($erro, 'PaymentRefNo inválido'),
        ));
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

    public function test_alocacao_rg_congela_classificacao_fiscal_da_linha_de_origem(): void
    {
        $fatura = $this->faturaEmitida();
        $recibo = $this->reciboRegularizacao($fatura, '100.00');
        $alocacao = $recibo->alocacoes_fiscais[0] ?? [];

        $this->assertSame('IVA', $alocacao['tax_type'] ?? null);
        $this->assertSame('NOR', $alocacao['tax_code'] ?? null);
        $this->assertNull($alocacao['tax_exemption_code'] ?? null);
        $this->assertSame((string) $fatura->linhas->first()->taxa_iva, $alocacao['tax_percentage'] ?? null);
    }

    public function test_alocacao_rg_congela_mencao_historica_da_isencao(): void
    {
        config(['faturacao.motivos_isencao_confirmados' => true]);

        $produto = Produto::create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'ISENTO-'.uniqid(),
            'nome' => 'Serviço isento',
            'unidade' => 'UN',
            'preco_unitario' => '100.00',
            'taxa_iva' => '0',
            'ativo' => true,
            'controla_stock' => false,
            'saft_product_type' => 'S',
            'saft_product_number_code' => 'ISENTO-'.uniqid(),
        ]);

        $rascunho = app(FaturaService::class)->criarRascunho($this->empresa, $this->cliente, [[
            'produto_id' => $produto->id,
            'descricao' => 'Serviço isento',
            'quantidade' => 1,
            'preco_unitario' => '100.00',
            'taxa_iva' => 0,
            'motivo_isencao' => 'M10',
            'tax_point_date' => now()->toDateString(),
        ]]);
        $fatura = app(FaturaService::class)->emitir($rascunho);
        $recibo = $this->reciboRegularizacao($fatura, '100.00');
        $alocacao = $recibo->alocacoes_fiscais[0] ?? [];
        $mencaoOrigem = $fatura->snapshot_fiscal['linhas'][0]['motivo_isencao']['mencao'] ?? null;

        $this->assertNotEmpty($mencaoOrigem);
        $this->assertSame($mencaoOrigem, $alocacao['tax_exemption_reason'] ?? null);
    }

    public function test_emissao_rg_preserva_classes_fiscais_diferentes_por_linha(): void
    {
        config(['faturacao.motivos_isencao_confirmados' => true]);

        $servico = app(FaturaService::class);
        $rascunho = $servico->criarRascunho($this->empresa, $this->cliente, [
            [
                'descricao' => 'Serviço tributado',
                'quantidade' => 1,
                'preco_unitario' => '100.00',
                'taxa_iva' => 14,
                'tax_point_date' => now()->toDateString(),
            ],
            [
                'descricao' => 'Operação isenta',
                'quantidade' => 1,
                'preco_unitario' => '100.00',
                'taxa_iva' => 0,
                'motivo_isencao' => 'M10',
                'tax_point_date' => now()->toDateString(),
            ],
        ]);
        $fatura = $servico->emitir($rascunho);

        $recibo = $this->reciboRegularizacao($fatura, '100.00');
        $alocacoes = $recibo->alocacoes_fiscais;

        // A alocação é feita por linha; classes diferentes não podem ser fundidas,
        // mas também não exigem bloquear um recibo que conserva cada classificação.
        $this->assertCount(2, $alocacoes);
        $this->assertSame('NOR', $alocacoes[0]['tax_code'] ?? null);
        $this->assertSame((string) $fatura->linhas->get(0)->taxa_iva, $alocacoes[0]['tax_percentage'] ?? null);
        $this->assertSame('ISE', $alocacoes[1]['tax_code'] ?? null);
        $this->assertSame('M10', $alocacoes[1]['tax_exemption_code'] ?? null);
        $this->assertSame((string) $fatura->linhas->get(1)->taxa_iva, $alocacoes[1]['tax_percentage'] ?? null);
        $this->assertNotEmpty($alocacoes[1]['tax_exemption_reason'] ?? null);
    }

    public function test_pre_validacao_detecta_classificacao_fiscal_alterada_na_alocacao_rg(): void
    {
        $fatura = $this->faturaEmitida();
        $recibo = $this->reciboRegularizacao($fatura, '100.00');
        $alocacoes = $recibo->alocacoes_fiscais;
        $alocacoes[0]['tax_code'] = 'ISE';

        $this->removerProtecoes();
        DB::table('recibos')->where('id', $recibo->id)->update([
            'alocacoes_fiscais' => json_encode($alocacoes, JSON_THROW_ON_ERROR),
        ]);

        $erros = app(SafTPreValidacao::class)->validar($this->empresa, now()->startOfYear(), now()->endOfYear());

        $this->assertNotEmpty(array_filter(
            $erros,
            fn ($erro) => str_contains($erro, 'classificação fiscal congelada'),
        ));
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

    public function test_servico_recusa_emitir_multicaixa_sem_mecanismo_especifico(): void
    {
        $fatura = $this->faturaEmitida();
        $recibosAntes = Recibo::withoutGlobalScopes()->count();

        try {
            app(ReciboService::class)->emitir(
                $this->empresa->id,
                $this->cliente->id,
                '100.00',
                'multicaixa',
                $fatura->id,
            );

            $this->fail('A emissão não devia aceitar Multicaixa sem mecanismo SAF-T específico.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('selecciona explicitamente MB, CD ou CC', $exception->getMessage());
        }

        $this->assertSame($recibosAntes, Recibo::withoutGlobalScopes()->count());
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

    public function test_pre_validacao_bloqueia_alocacoes_que_nao_reconciliam_com_o_recibo(): void
    {
        $fatura = $this->faturaEmitida();
        $recibo = app(ReciboService::class)->emitirRegularizacao($this->empresa->id, $this->cliente->id, '100.00', 'transferencia', $fatura->id);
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
            fn ($erro) => str_contains($erro, 'base, IVA e bruto das alocações do recibo'),
        ));
    }

    public function test_pre_validacao_detecta_excesso_acumulado_na_mesma_linha_fiscal(): void
    {
        $produto = Produto::create([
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
            ['produto_id' => $produto->id, 'descricao' => 'Segunda linha tributada', 'quantidade' => 1, 'preco_unitario' => '500.00', 'taxa_iva' => 14, 'tax_point_date' => now()->toDateString()],
        ]);
        $servico->emitir($rascunho);
        $fatura = Fatura::withoutGlobalScopes()->findOrFail($rascunho->id);
        $primeiro = app(ReciboService::class)->emitirRegularizacao($this->empresa->id, $this->cliente->id, '820.00', 'transferencia', $fatura->id);
        $segundo = app(ReciboService::class)->emitirRegularizacao($this->empresa->id, $this->cliente->id, '820.00', 'transferencia', $fatura->id);
        $this->removerProtecoes();

        foreach ([$primeiro, $segundo] as $recibo) {
            $alocacoes = [
                [
                    'lineNo' => 1,
                    'sourceDocumentNo' => (string) $fatura->numero_documento,
                    'sourceDocumentDate' => $fatura->data_emissao->format('Y-m-d'),
                    'valor_sem_iva_centimos' => 71930,
                    'valor_iva_centimos' => 10070,
                    'valor_total_centimos' => 82000,
                    'tax_type' => 'IVA',
                    'tax_code' => 'NOR',
                    'tax_exemption_code' => null,
                    'tax_exemption_reason' => null,
                    'tax_percentage' => (string) $fatura->linhas->get(0)->taxa_iva,
                ],
                [
                    'lineNo' => 2,
                    'sourceDocumentNo' => (string) $fatura->numero_documento,
                    'sourceDocumentDate' => $fatura->data_emissao->format('Y-m-d'),
                    'valor_sem_iva_centimos' => 0,
                    'valor_iva_centimos' => 0,
                    'valor_total_centimos' => 0,
                    'tax_type' => 'IVA',
                    'tax_code' => 'NOR',
                    'tax_exemption_code' => null,
                    'tax_exemption_reason' => null,
                    'tax_percentage' => (string) $fatura->linhas->get(1)->taxa_iva,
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
