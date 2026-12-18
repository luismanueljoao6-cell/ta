<?php

namespace Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cabeçalhos de segurança em todas as respostas do grupo 'web'.
 *
 * A CSP é aplicada apenas às páginas HTML das rotas abrangidas. O Core
 * respeita CORE_CSP_MODO; os módulos ainda em migração permanecem sempre
 * em Report-Only até validação própria, mesmo quando o Core usa enforce.
 */
class CabecalhosDeSeguranca
{
    public function handle(Request $request, Closure $next): Response
    {
        $aplicarCabecalhos = (bool) config('core.seguranca.cabecalhos', true);
        $modoCsp = $this->modoCspDaRota($request);

        $nonce = null;
        if ($aplicarCabecalhos && $modoCsp !== 'off') {
            // O nonce tem de existir antes da renderização Blade e é único por resposta.
            Vite::useCspNonce();
            $nonce = Vite::cspNonce();
        }

        $resposta = $next($request);

        if (! $aplicarCabecalhos) {
            return $resposta;
        }

        $cabecalhos = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=()',
        ];

        if ($request->isSecure()) {
            $cabecalhos['Strict-Transport-Security'] = 'max-age=31536000';
        }

        $tipoConteudo = strtolower((string) $resposta->headers->get('Content-Type'));
        $respostaHtml = str_starts_with($tipoConteudo, 'text/html');

        if ($nonce !== null && $respostaHtml) {
            // HTML com nonce não pode ser reutilizado por caches partilhadas.
            $diretivasCache = array_filter(
                array_map('trim', explode(',', (string) $resposta->headers->get('Cache-Control'))),
                fn (string $diretiva): bool => $diretiva !== ''
                    && strtolower($diretiva) !== 'public'
                    && ! str_starts_with(strtolower($diretiva), 's-maxage=')
            );
            $diretivasCache[] = 'private';
            $resposta->headers->set('Cache-Control', implode(', ', array_unique($diretivasCache)));

            $politica = implode('; ', [
                "default-src 'self'",
                "base-uri 'self'",
                "form-action 'self'",
                "frame-ancestors 'self'",
                "frame-src 'self' https://www.youtube.com https://open.spotify.com",
                "object-src 'none'",
                "script-src 'nonce-{$nonce}' 'strict-dynamic'",
                "script-src-attr 'none'",
                "style-src 'self' 'nonce-{$nonce}' https://fonts.bunny.net",
                "style-src-attr 'none'",
                "font-src 'self' https://fonts.bunny.net data:",
                "img-src 'self' data: blob:",
                "connect-src 'self'",
                'report-uri /api/csp-report',
            ]);

            $nomeCsp = $modoCsp === 'enforce'
                ? 'Content-Security-Policy'
                : 'Content-Security-Policy-Report-Only';
            $cabecalhos[$nomeCsp] = $politica;
        }

        foreach ($cabecalhos as $nome => $valor) {
            if (! $resposta->headers->has($nome)) {
                $resposta->headers->set($nome, $valor);
            }
        }

        return $resposta;
    }

    private function modoCspDaRota(Request $request): string
    {
        $rota = $request->route();
        $nomeRota = $rota?->getName();
        $acaoRota = $rota?->getActionName();
        $acaoDoCore = is_string($acaoRota)
            && str_starts_with($acaoRota, 'Modules\\Core\\Http\\Controllers\\');

        $rotaCore = $nomeRota === 'inicio'
            || (is_string($nomeRota)
                && (str_starts_with($nomeRota, 'core.')
                    || str_starts_with($nomeRota, 'password.')
                    || str_starts_with($nomeRota, 'verification.')))
            || $acaoDoCore;

        $modo = config('core.seguranca.csp_modo', 'report-only');
        if (! in_array($modo, ['off', 'report-only', 'enforce'], true)) {
            $modo = 'report-only';
        }

        // Só o Core e a página pública seguem o modo global. Todas as restantes
        // rotas web, incluindo módulos novos ou sem nome convencional, ficam
        // em Report-Only até terem auditoria própria. "off" é sempre explícito.
        if (! $rotaCore && $modo !== 'off') {
            return 'report-only';
        }

        return $modo;
    }
}
