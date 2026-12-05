<?php

namespace Modules\EstudioMusica\Notifications\Channels;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Modules\Core\Notifications\Exceptions\ResultadoIndeterminadoException;
use Modules\Core\Notifications\Support\FalhaDeLigacao;
use Modules\EstudioMusica\Notifications\Channels\Contracts\CanalSmsInterface;
use Modules\EstudioMusica\Support\NumeroTelefone;
use Throwable;

/**
 * Integração com a API REST da Twilio para SMS. Tal como o
 * WhatsAppCloudApiChannel, o formato do endpoint foi reconstruído a partir
 * da documentação pública (https://www.twilio.com/docs/sms/api), não
 * testado com uma conta real — confirma antes de produção, incluindo se a
 * Twilio cobre entrega de SMS para números angolanos na tua conta.
 */
class TwilioSmsChannel implements CanalSmsInterface
{
    protected ?string $accountSid;

    protected ?string $authToken;

    protected ?string $numeroRemetente;

    public function __construct()
    {
        $this->accountSid = config('estudiomusica.sms.account_sid');
        $this->authToken = config('estudiomusica.sms.auth_token');
        $this->numeroRemetente = config('estudiomusica.sms.numero_remetente');
    }

    public function identificador(): string
    {
        return 'twilio';
    }

    public function enviar(string $destino, string $mensagem): bool
    {
        if (! $this->accountSid || ! $this->authToken || ! $this->numeroRemetente) {
            Log::warning('[EstudioMusica] Twilio SMS sem credenciais configuradas — mensagem não enviada.', [
                'destino' => NumeroTelefone::mascarar($destino),
            ]);

            return false;
        }

        $numero = NumeroTelefone::internacional($destino);

        if ($numero === null) {
            Log::warning('[EstudioMusica] Twilio SMS: número de telefone inválido — mensagem não enviada.', [
                'destino' => NumeroTelefone::mascarar($destino),
            ]);

            return false;
        }

        try {
            Http::asForm()
                ->withBasicAuth($this->accountSid, $this->authToken)
                ->timeout(10)
                ->post("https://api.twilio.com/2010-04-01/Accounts/{$this->accountSid}/Messages.json", [
                    'To' => '+'.$numero,
                    'From' => $this->numeroRemetente,
                    'Body' => $mensagem,
                ])
                ->throw();

            return true;
        } catch (RequestException $e) {
            Log::error('Twilio: falha HTTP ao enviar SMS', [
                'destino' => NumeroTelefone::mascarar($destino),
                'status' => $e->response?->status(),
                'corpo' => mb_substr((string) $e->response?->body(), 0, 300),
            ]);

            $status = $e->response?->status();

            if ($status === null || $status >= 500) {
                throw new ResultadoIndeterminadoException(
                    'Twilio SMS respondeu com erro de servidor; a aceitação da mensagem não pode ser excluída.',
                    0,
                    $e,
                );
            }

            // Resposta 4xx: rejeição explícita do fornecedor.
            return false;
        } catch (ConnectionException $e) {
            Log::error('Twilio SMS: falha de ligação ao enviar mensagem', [
                'destino' => NumeroTelefone::mascarar($destino),
                'erro' => $e->getMessage(),
            ]);

            if (FalhaDeLigacao::foiAntesDoEnvio($e)) {
                return false; // o pedido nem saiu: seguro repetir
            }

            // Timeout ou ligação cortada: o fornecedor pode já ter enviado a mensagem.
            throw new ResultadoIndeterminadoException('Twilio SMS: ligação interrompida ou tempo esgotado depois do pedido.', 0, $e);
        } catch (Throwable $e) {
            Log::error('Twilio: erro inesperado ao enviar SMS', [
                'destino' => NumeroTelefone::mascarar($destino),
                'erro' => $e->getMessage(),
            ]);

            throw new ResultadoIndeterminadoException(
                'Erro inesperado no Twilio SMS; não é possível determinar se a mensagem foi aceite.',
                0,
                $e,
            );
        }
    }
}
