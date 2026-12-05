<?php

namespace Modules\Atelier\Services\Notificacoes;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Modules\Atelier\Exceptions\NotificacaoException;
use Modules\Atelier\Services\Notificacoes\Contracts\CanalNotificacaoInterface;
use Modules\Atelier\Support\FalhaDeLigacao;
use Modules\Atelier\Support\NumeroTelefone;
use Modules\Atelier\Support\TransferenciaInternacional;

/**
 * IMPORTANTE — À SEMELHANÇA DA ProxyPayGateway (módulo Subscricoes): esta
 * classe foi escrita com base na documentação pública da WhatsApp Business
 * Cloud API, NÃO testada contra uma conta/número reais (sem esses, e sem
 * acesso à rede neste ambiente de desenvolvimento). Confirma antes de
 * produção:
 *   - o endpoint exato da versão da Graph API em uso;
 *   - se a mensagem exige um "template" pré-aprovado pela Meta fora da
 *     janela de 24h de conversa (mensagens de lembrete/notificação
 *     tipicamente exigem template, não texto livre);
 *   - o formato exato do número (com/sem "+", código do país).
 *
 * Os logs nunca incluem o número completo (dado pessoal) nem o corpo bruto
 * da resposta do fornecedor.
 */
class WhatsAppCanal implements CanalNotificacaoInterface
{
    public function identificador(): string
    {
        return 'whatsapp';
    }

    public function enviar(string $destino, string $mensagem): void
    {
        if (! TransferenciaInternacional::permitida()) {
            throw NotificacaoException::transferenciaNaoAutorizada('whatsapp');
        }

        $baseUrl = config('atelier.whatsapp.base_url');
        $token = config('atelier.whatsapp.token');
        $numeroId = config('atelier.whatsapp.numero_remetente_id');

        if (! $baseUrl || ! $token || ! $numeroId) {
            throw NotificacaoException::naoConfigurado('whatsapp');
        }

        try {
            // TODO: confirmar o formato exato do payload (texto livre vs.
            // template) contra a documentação atual antes de usar em produção.
            $resposta = Http::withToken($token)
                ->timeout((int) config('atelier.http_timeout_segundos', 15))
                ->post("{$baseUrl}/{$numeroId}/messages", [
                    'messaging_product' => 'whatsapp',
                    'to' => $destino,
                    'type' => 'text',
                    'text' => ['body' => $mensagem],
                ]);
        } catch (ConnectionException $e) {
            Log::error('Falha de ligação ao enviar WhatsApp', ['destino' => NumeroTelefone::mascarar($destino)]);

            if (FalhaDeLigacao::foiAntesDoEnvio($e)) {
                throw NotificacaoException::falhaNoEnvio('whatsapp', 'Sem ligação ao fornecedor (rede indisponível).');
            }

            // Tempo esgotado ou ligação cortada: o fornecedor pode já ter recebido a mensagem.
            throw NotificacaoException::resultadoIndeterminado('whatsapp', 'ligação interrompida ou tempo esgotado depois do pedido.');
        }

        if ($resposta->serverError()) {
            Log::error('Resultado indeterminado ao enviar WhatsApp: resposta 5xx do fornecedor.', [
                'destino' => NumeroTelefone::mascarar($destino),
                'status' => $resposta->status(),
                'resposta' => 'omitida_por_seguranca',
            ]);

            // Uma resposta 5xx não prova que o fornecedor não aceitou a mensagem.
            // Mantém o estado desconhecido para impedir um envio duplicado.
            throw NotificacaoException::resultadoIndeterminado(
                'whatsapp',
                'fornecedor respondeu HTTP '.$resposta->status().' depois do pedido.',
            );
        }

        if ($resposta->failed()) {
            Log::error('Falha ao enviar WhatsApp', [
                'destino' => NumeroTelefone::mascarar($destino),
                'status' => $resposta->status(),
                'resposta' => 'omitida_por_seguranca',
            ]);

            throw NotificacaoException::falhaNoEnvio('whatsapp', 'Fornecedor recusou o pedido (HTTP '.$resposta->status().').');
        }
    }
}
