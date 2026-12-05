<?php

namespace Modules\EstudioMusica\Notifications\Channels;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Modules\Core\Notifications\Exceptions\ResultadoIndeterminadoException;
use Modules\Core\Notifications\Support\FalhaDeLigacao;
use Modules\EstudioMusica\Notifications\Channels\Contracts\CanalWhatsAppInterface;
use Modules\EstudioMusica\Support\NumeroTelefone;
use Throwable;

/**
 * Integração com a WhatsApp Cloud API (Meta). Escolhida em vez do Twilio
 * WhatsApp por ser a via direta com o dono do produto (sem intermediário).
 *
 * IMPORTANTE: o formato do endpoint e do payload abaixo foi reconstruído a
 * partir da documentação pública da Meta for Developers, não de uma
 * chamada real testada com credenciais válidas (este ambiente não tem
 * acesso à rede). Confirma o formato atual em
 * https://developers.facebook.com/docs/whatsapp/cloud-api antes de ires
 * para produção — em particular, mensagens fora de uma janela de 24h de
 * conversação exigem um "message template" pré-aprovado pela Meta em vez
 * de texto livre; este canal assume texto livre (`type: text`), o que só
 * funciona dentro dessa janela.
 */
class WhatsAppCloudApiChannel implements CanalWhatsAppInterface
{
    protected string $baseUrl;

    protected ?string $phoneNumberId;

    protected ?string $tokenAcesso;

    public function __construct()
    {
        $this->baseUrl = rtrim(config('estudiomusica.whatsapp_cloud_api.base_url'), '/');
        $this->phoneNumberId = config('estudiomusica.whatsapp_cloud_api.phone_number_id');
        $this->tokenAcesso = config('estudiomusica.whatsapp_cloud_api.token_acesso');
    }

    public function identificador(): string
    {
        return 'whatsapp_cloud_api';
    }

    public function enviar(string $destino, string $mensagem): bool
    {
        if (! $this->phoneNumberId || ! $this->tokenAcesso) {
            Log::warning('[EstudioMusica] WhatsApp Cloud API sem credenciais configuradas — mensagem não enviada.', [
                'destino' => NumeroTelefone::mascarar($destino),
            ]);

            return false;
        }

        $numero = NumeroTelefone::internacional($destino);

        if ($numero === null) {
            Log::warning('[EstudioMusica] WhatsApp: número de telefone inválido — mensagem não enviada.', [
                'destino' => NumeroTelefone::mascarar($destino),
            ]);

            return false;
        }

        try {
            Http::withToken($this->tokenAcesso)
                ->acceptJson()
                ->timeout(10)
                ->post("{$this->baseUrl}/{$this->phoneNumberId}/messages", [
                    'messaging_product' => 'whatsapp',
                    'to' => $numero,
                    'type' => 'text',
                    'text' => ['body' => $mensagem],
                ])
                ->throw();

            return true;
        } catch (RequestException $e) {
            Log::error('WhatsApp Cloud API: falha HTTP ao enviar mensagem', [
                'destino' => NumeroTelefone::mascarar($destino),
                'status' => $e->response?->status(),
                'corpo' => mb_substr((string) $e->response?->body(), 0, 300),
            ]);

            $status = $e->response?->status();

            if ($status === null || $status >= 500) {
                throw new ResultadoIndeterminadoException(
                    'WhatsApp Cloud API respondeu com erro de servidor; a aceitação da mensagem não pode ser excluída.',
                    0,
                    $e,
                );
            }

            // Resposta 4xx: rejeição explícita do fornecedor; fallback é seguro.
            return false;
        } catch (ConnectionException $e) {
            Log::error('WhatsApp Cloud API: falha de ligação ao enviar mensagem', [
                'destino' => NumeroTelefone::mascarar($destino),
                'erro' => $e->getMessage(),
            ]);

            if (FalhaDeLigacao::foiAntesDoEnvio($e)) {
                return false; // o pedido nem saiu: seguro repetir
            }

            // Timeout ou ligação cortada: o fornecedor pode já ter enviado a mensagem.
            throw new ResultadoIndeterminadoException('WhatsApp Cloud API: ligação interrompida ou tempo esgotado depois do pedido.', 0, $e);
        } catch (Throwable $e) {
            Log::error('WhatsApp Cloud API: erro inesperado ao enviar mensagem', [
                'destino' => NumeroTelefone::mascarar($destino),
                'erro' => $e->getMessage(),
            ]);

            throw new ResultadoIndeterminadoException(
                'Erro inesperado no WhatsApp Cloud API; não é possível determinar se a mensagem foi aceite.',
                0,
                $e,
            );
        }
    }
}
