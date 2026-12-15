<?php

namespace Modules\Subscricoes\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Modules\Core\Models\Empresa;
use Modules\Core\Services\TenantManager;
use Modules\Subscricoes\Exceptions\GatewayPagamentoException;
use Modules\Subscricoes\Jobs\ProcessarPagamentoConfirmadoJob;
use Modules\Subscricoes\Models\Pagamento;
use Modules\Subscricoes\Models\Plano;
use Modules\Subscricoes\Models\Subscricao;
use Modules\Subscricoes\Models\WebhookEvento;
use Modules\Subscricoes\Services\Gateways\Contracts\GatewayPagamentoInterface;
use Modules\Subscricoes\Services\Gateways\ProxyPayGateway;
use Modules\Subscricoes\Services\PagamentoService;
use Modules\Subscricoes\Services\SubscricaoService;
use Tests\TestCase;

class GatewayRenovacaoFalso implements GatewayPagamentoInterface
{
    public function identificador(): string
    {
        return 'proxypay';
    }

    public function gerarReferencia(Pagamento $pagamento): array
    {
        return ['referencia_externa' => '9'.str_pad((string) $pagamento->id, 8, '0', STR_PAD_LEFT), 'payload' => ['entity_id' => '12345']];
    }

    public function validarPedidoWebhook(Request $request): bool
    {
        return true;
    }

    public function interpretarNotificacao(Request $request): array
    {
        return ['referencia_externa' => 'x', 'estado' => 'confirmado', 'payload' => []];
    }
}

class WebhookInboxTest extends TestCase
{
    use RefreshDatabase;

    private const SEGREDO = 'chave-de-teste';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'subscricoes.gateway' => 'proxypay',
            'subscricoes.gateways.proxypay.api_key' => self::SEGREDO,
            'subscricoes.gateways.proxypay.entity_id' => '12345',
        ]);
    }

    protected function pagamentoPendente(string $nif, string $referencia): Pagamento
    {
        return app(TenantManager::class)->semTenant(function () use ($nif, $referencia) {
            $empresa = Empresa::create(['nome_comercial' => 'Empresa '.$nif, 'nif' => $nif]);
            $plano = Plano::create(['nome' => 'Plano '.$nif, 'slug' => 'plano-'.$nif, 'preco' => 9900, 'periodo_dias' => 30]);

            $subscricao = Subscricao::create([
                'empresa_id' => $empresa->id,
                'plano_id' => $plano->id,
                'periodo_dias' => 30,
                'preco' => 9900,
                'moeda' => 'AOA',
                'limites' => [],
                'servicos' => [],
                'estado' => 'pendente',
                'renovacao_automatica' => true,
            ]);

            return Pagamento::create([
                'empresa_id' => $empresa->id,
                'subscricao_id' => $subscricao->id,
                'gateway' => 'proxypay',
                'referencia_externa' => $referencia,
                'valor' => '9900.00',
                'moeda' => 'AOA',
                'estado' => 'pendente',
                'payload_bruto' => ['entity_id' => '12345'],
                'expira_em' => now()->addDays(3),
            ]);
        });
    }

    protected function enviar(string $corpo, ?string $assinatura = null)
    {
        $assinatura ??= hash_hmac('sha256', $corpo, self::SEGREDO);

        return $this->call('POST', '/api/webhooks/proxypay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_SIGNATURE' => $assinatura,
        ], $corpo);
    }

    public function test_webhook_valido_e_guardado_antes_de_ser_processado(): void
    {
        $pagamento = $this->pagamentoPendente('820000001', '123456789');

        $this->enviar('{"reference_id":"123456789","amount":"9900.00"}')->assertOk();

        $evento = WebhookEvento::query()->firstOrFail();
        $this->assertSame('123456789', $evento->referencia_externa);
        $this->assertSame(WebhookEvento::PROCESSADO, $evento->estado);
        $this->assertSame('confirmado', Pagamento::withoutGlobalScopes()->find($pagamento->id)->estado);
    }

    public function test_webhook_duplicado_nao_duplica_evento_nem_estende_a_subscricao(): void
    {
        $pagamento = $this->pagamentoPendente('820000002', '123456790');
        $corpo = '{"reference_id":"123456790","amount":"9900.00"}';

        $this->enviar($corpo)->assertOk();
        $terminaEm = Subscricao::withoutGlobalScopes()->find($pagamento->subscricao_id)->termina_em;

        $this->enviar($corpo)->assertOk();

        $this->assertSame(1, WebhookEvento::query()->count());
        $this->assertSame(2, WebhookEvento::query()->first()->recebimentos);
        $this->assertEquals(
            $terminaEm,
            Subscricao::withoutGlobalScopes()->find($pagamento->subscricao_id)->termina_em
        );
    }

    public function test_webhook_repetido_com_valor_divergente_e_rejeitado_sem_alterar_a_subscricao(): void
    {
        $pagamento = $this->pagamentoPendente('820000007', '123456795');

        $this->enviar('{"reference_id":"123456795","amount":"9900.00"}')->assertOk();
        $terminaEm = Subscricao::withoutGlobalScopes()->find($pagamento->subscricao_id)->termina_em;

        // Corpo diferente: deve entrar como novo evento, não como duplicado exacto.
        $this->enviar('{"reference_id":"123456795","amount":"9900.01"}')->assertOk();

        $eventos = WebhookEvento::query()->orderBy('id')->get();

        $this->assertSame(2, $eventos->count());
        $this->assertSame(WebhookEvento::PROCESSADO, $eventos[0]->estado);
        $this->assertSame(WebhookEvento::REJEITADO, $eventos[1]->estado);
        $this->assertSame('confirmado', Pagamento::withoutGlobalScopes()->find($pagamento->id)->estado);
        $this->assertEquals(
            $terminaEm,
            Subscricao::withoutGlobalScopes()->find($pagamento->subscricao_id)->termina_em
        );
    }

    public function test_webhook_autenticado_mas_ilegivel_fica_guardado_para_revisao(): void
    {
        $this->enviar('{"sem_referencia":true}')->assertOk();

        $evento = WebhookEvento::query()->firstOrFail();
        $this->assertSame(WebhookEvento::ILEGIVEL, $evento->estado);
        $this->assertSame('Notificação autenticada não pôde ser interpretada; revisão manual necessária.', $evento->motivo_falha);
        $this->assertStringContainsString('sem_referencia', $evento->corpo_bruto);
    }

    public function test_webhook_com_assinatura_invalida_e_rejeitado_e_nao_e_guardado(): void
    {
        $this->enviar('{"reference_id":"1"}', str_repeat('0', 64))->assertStatus(401);

        $this->assertSame(0, WebhookEvento::query()->count());
    }

    public function test_reconciliacao_reprocessa_evento_guardado_e_nao_processado(): void
    {
        $pagamento = $this->pagamentoPendente('820000003', '123456791');

        $evento = WebhookEvento::query()->create([
            'gateway' => 'proxypay',
            'chave_evento' => hash('sha256', 'teste-reconciliacao'),
            'corpo_bruto' => '{"reference_id":"123456791","amount":"9900.00"}',
            'estado' => WebhookEvento::RECEBIDO,
        ]);
        WebhookEvento::query()->whereKey($evento->id)->update(['updated_at' => now()->subHour()]);

        Artisan::call('subscricoes:reconciliar');

        $this->assertSame('confirmado', Pagamento::withoutGlobalScopes()->find($pagamento->id)->estado);
        $this->assertSame(WebhookEvento::PROCESSADO, $evento->fresh()->estado);
    }

    public function test_falha_terminal_na_fila_nao_persiste_dados_sensiveis_nem_em_failed_jobs(): void
    {
        $segredo = 'CANARIO-NAO-PERSISTIR-REF-VALOR-PAYLOAD';
        config(['queue.default' => 'database']);

        $evento = WebhookEvento::query()->create([
            'gateway' => 'proxypay',
            'chave_evento' => hash('sha256', 'fila-terminal-segura'),
            'referencia_externa' => 'ref-privada-123',
            'valor' => '9900.00',
            'corpo_bruto' => json_encode([
                'reference_id' => 'ref-privada-123',
                'amount' => '9900.00',
                'token' => $segredo,
            ], JSON_THROW_ON_ERROR),
            'estado' => WebhookEvento::RECEBIDO,
        ]);

        $gateway = \Mockery::mock(GatewayPagamentoInterface::class);
        $gateway->shouldReceive('identificador')->andReturn('proxypay');
        $this->app->instance(GatewayPagamentoInterface::class, $gateway);

        $pagamentoService = \Mockery::mock(PagamentoService::class);
        $pagamentoService->shouldReceive('localizarPorReferencia')
            ->once()
            ->with('ref-privada-123')
            ->andThrow(new \RuntimeException($segredo));
        $this->app->instance(PagamentoService::class, $pagamentoService);

        Log::spy();

        $job = new ProcessarPagamentoConfirmadoJob((int) $evento->id);
        $job->tries = 1;
        Queue::connection('database')->push($job);

        $payloadFila = (string) DB::table('jobs')->value('payload');
        $this->assertNotSame('', $payloadFila);
        $this->assertStringNotContainsString($segredo, $payloadFila);
        $dadosFila = json_decode($payloadFila, true, 512, JSON_THROW_ON_ERROR);
        $comando = $dadosFila['data']['command'] ?? null;
        $this->assertIsString($comando);
        $this->assertStringNotContainsString($segredo, $comando);
        $this->assertStringNotContainsString('ref-privada-123', $comando);
        $this->assertStringNotContainsString('9900.00', $comando);

        Artisan::call('queue:work', [
            'connection' => 'database',
            '--once' => true,
            '--sleep' => 0,
            '--tries' => 1,
        ]);

        $falha = DB::table('failed_jobs')->latest('id')->first();
        $this->assertNotNull($falha);
        $this->assertStringNotContainsString($segredo, (string) $falha->payload);
        $this->assertStringNotContainsString($segredo, (string) $falha->exception);
        $this->assertStringNotContainsString('ref-privada-123', (string) $falha->payload);
        $this->assertStringNotContainsString('9900.00', (string) $falha->payload);
        $this->assertSame('Falha interna ao processar o pagamento.', $evento->fresh()->motivo_falha);

        Log::shouldHaveReceived('error')->twice()->withArgs(
            fn (string $mensagem, array $contexto): bool => ! str_contains(json_encode([$mensagem, $contexto]), $segredo)
        );
    }

    public function test_job_serializa_apenas_id_e_nao_persiste_excecao_original(): void
    {
        $segredo = 'token-e-dados-internos-NAO-PERSISTIR';
        $evento = WebhookEvento::query()->create([
            'gateway' => 'proxypay',
            'chave_evento' => hash('sha256', 'webhook-erro-sensivel'),
            'corpo_bruto' => json_encode(['reference_id' => 'ref-webhook', 'amount' => '9900.00', 'segredo' => $segredo], JSON_THROW_ON_ERROR),
            'estado' => WebhookEvento::RECEBIDO,
        ]);

        $job = new ProcessarPagamentoConfirmadoJob((int) $evento->id);
        $this->assertStringNotContainsString($segredo, serialize($job));

        $gateway = \Mockery::mock(GatewayPagamentoInterface::class);
        $gateway->shouldReceive('identificador')->once()->andReturn('proxypay');
        $gateway->shouldReceive('interpretarNotificacao')->once()->andReturn([
            'referencia_externa' => 'ref-webhook',
            'valor' => '9900.00',
            'payload' => ['resposta' => $segredo],
        ]);

        $pagamentoService = \Mockery::mock(PagamentoService::class);
        $pagamentoService->shouldReceive('localizarPorReferencia')
            ->once()
            ->with('ref-webhook')
            ->andThrow(new \RuntimeException($segredo));

        Log::spy();

        try {
            $job->handle($pagamentoService, $gateway);
            $this->fail('O job deve relançar uma exceção sanitizada para permitir retry.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Falha interna ao processar o pagamento.', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }

        $evento->refresh();
        $this->assertSame(WebhookEvento::FALHADO, $evento->estado);
        $this->assertSame('Falha interna ao processar o pagamento.', $evento->motivo_falha);

        Log::shouldHaveReceived('error')->once()->withArgs(
            fn (string $mensagem, array $contexto): bool => $mensagem === 'Processamento de webhook falhou; será aplicada nova tentativa.'
                && ! str_contains(json_encode($contexto), $segredo)
        );

        $job->failed(new \RuntimeException($segredo));
        $this->assertSame('Falha interna ao processar o pagamento.', $evento->fresh()->motivo_falha);
    }

    public function test_gateway_proxypay_exige_entidade_configurada_antes_de_cobrar(): void
    {
        config(['subscricoes.gateways.proxypay.entity_id' => null]);
        $pagamento = $this->pagamentoPendente('820000004', '123456792');

        $this->expectException(GatewayPagamentoException::class);

        (new ProxyPayGateway)->gerarReferencia($pagamento);
    }

    public function test_pagamento_expoe_a_entidade_multicaixa(): void
    {
        $pagamento = $this->pagamentoPendente('820000005', '123456793');

        $this->assertSame('12345', $pagamento->entidade());
    }

    public function test_renovacao_mantem_o_preco_contratado_mesmo_que_o_plano_mude(): void
    {
        $this->app->singleton(GatewayPagamentoInterface::class, fn () => new GatewayRenovacaoFalso);
        $pagamento = $this->pagamentoPendente('820000006', '123456794');

        $subscricao = Subscricao::withoutGlobalScopes()->find($pagamento->subscricao_id);
        $subscricao->update(['estado' => 'ativa', 'inicio_em' => now()->subDays(27), 'termina_em' => now()->addDays(3)]);
        Pagamento::withoutGlobalScopes()->whereKey($pagamento->id)->update(['estado' => 'confirmado']);
        Plano::query()->whereKey($subscricao->plano_id)->update(['preco' => 15000]);

        $renovacao = app(SubscricaoService::class)->gerarRenovacao($subscricao->fresh());

        $this->assertSame('9900.00', (string) $renovacao->valor);
    }
}
