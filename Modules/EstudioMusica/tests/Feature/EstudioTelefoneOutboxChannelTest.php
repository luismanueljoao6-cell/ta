<?php

namespace Modules\EstudioMusica\Tests\Feature;

use Modules\Core\Models\NotificationOutbox;
use Modules\Core\Notifications\Exceptions\ResultadoIndeterminadoException;
use Modules\EstudioMusica\Notifications\Channels\Contracts\CanalSmsInterface;
use Modules\EstudioMusica\Notifications\Channels\Contracts\CanalWhatsAppInterface;
use Modules\EstudioMusica\Notifications\Outbox\EstudioTelefoneOutboxChannel;
use Tests\TestCase;

class EstudioTelefoneOutboxChannelTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['estudiomusica.exigir_autorizacao_apd' => false]);
    }

    public function test_sms_e_usado_depois_de_rejeicao_explicita_do_whatsapp(): void
    {
        $whatsapp = $this->mock(CanalWhatsAppInterface::class);
        $sms = $this->mock(CanalSmsInterface::class);

        $whatsapp->shouldReceive('enviar')->once()->with('923000000', 'Mensagem')->andReturnFalse();
        $whatsapp->shouldReceive('identificador')->once()->andReturn('whatsapp');
        $sms->shouldReceive('enviar')->once()->with('923000000', 'Mensagem')->andReturnTrue();
        $sms->shouldReceive('identificador')->once()->andReturn('sms');

        $resultado = (new EstudioTelefoneOutboxChannel($whatsapp, $sms))->send($this->notificacao());

        $this->assertTrue($resultado->accepted);
        $this->assertSame('sms', $resultado->provider);
    }

    public function test_whatsapp_aceite_nao_dispara_sms(): void
    {
        $whatsapp = $this->mock(CanalWhatsAppInterface::class);
        $sms = $this->mock(CanalSmsInterface::class);

        $whatsapp->shouldReceive('enviar')->once()->andReturnTrue();
        $whatsapp->shouldReceive('identificador')->once()->andReturn('whatsapp');
        $sms->shouldNotReceive('enviar');

        $resultado = (new EstudioTelefoneOutboxChannel($whatsapp, $sms))->send($this->notificacao());

        $this->assertTrue($resultado->accepted);
        $this->assertSame('whatsapp', $resultado->provider);
    }

    public function test_excecao_no_whatsapp_fica_indeterminada_e_nao_dispara_sms(): void
    {
        $whatsapp = $this->mock(CanalWhatsAppInterface::class);
        $sms = $this->mock(CanalSmsInterface::class);

        $whatsapp->shouldReceive('enviar')->once()->andThrow(new \RuntimeException('timeout'));
        $sms->shouldNotReceive('enviar');

        $this->expectException(ResultadoIndeterminadoException::class);

        (new EstudioTelefoneOutboxChannel($whatsapp, $sms))->send($this->notificacao());
    }

    private function notificacao(): NotificationOutbox
    {
        return (new NotificationOutbox)->forceFill([
            'empresa_id' => 1,
            'recipient' => '923000000',
            'payload' => ['message' => 'Mensagem'],
        ]);
    }
}
