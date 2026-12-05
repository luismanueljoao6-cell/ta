<?php

namespace Modules\EstudioMusica\Tests\Feature;

use Illuminate\Support\Facades\Http;
use Modules\Core\Notifications\Exceptions\ResultadoIndeterminadoException;
use Modules\EstudioMusica\Notifications\Channels\WhatsAppCloudApiChannel;
use Tests\TestCase;

class WhatsAppCloudApiResultadoIncertoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'estudiomusica.whatsapp_cloud_api.base_url' => 'https://graph.facebook.com/v23.0',
            'estudiomusica.whatsapp_cloud_api.phone_number_id' => '123456',
            'estudiomusica.whatsapp_cloud_api.token_acesso' => 'token-de-teste',
        ]);
    }

    public function test_resposta_5xx_nao_e_tratada_como_rejeicao_explicita(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => 'server error'], 500)]);

        $this->expectException(ResultadoIndeterminadoException::class);

        app(WhatsAppCloudApiChannel::class)->enviar('244923000000', 'Mensagem');
    }

    public function test_resposta_4xx_e_rejeicao_explicita(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => 'invalid recipient'], 400)]);

        $resultado = app(WhatsAppCloudApiChannel::class)->enviar('244923000000', 'Mensagem');

        $this->assertFalse($resultado);
    }
}
