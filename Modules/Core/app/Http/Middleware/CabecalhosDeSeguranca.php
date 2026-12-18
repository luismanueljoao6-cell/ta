<?php

namespace Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cabeçalhos de segurança em todas as respostas do grupo 'web'.
 *
 * A política CSP cobre todas as respostas do grupo web. O modo é controlado
 * exclusivamente por CORE_CSP_MODO (off, report-only ou enforce).
 */
class CabecalhosDeSeguranca
{
    public function handle(Request $request, Closure $next): Response
    {
        $aplicarCabecalhos = (bool) config('core.seguranca.cabecalhos', true);
        $modoCsp = config('core.seguranca.csp_modo', 'report-only');
        if (! in_array($modoCsp, ['off', 'report-only', 'enforce'], true)) {
            $modoCsp = 'report-only';
        }

        $nonce = null;
        if ($aplicarCabecalhos && $modoCsp !== 'off') {
            // Um nonce novo por resposta autoriza apenas os scripts/estilos
            // emitidos pela aplicação e impede reutilização entre pedidos.
            Vite::useCspNonce();
            $nonce = Vite::cspNonce();
        }

        $resposta = $next($request);

        if (! $aplicarCabecalhos) {
            return $resposta;
        }

        if ($nonce !== null && str_starts_with(strtolower((string) $resposta->headers->get('Content-Type')), 'text/html')) {
            // Evita que caches partilhadas reutilizem HTML com um nonce de outro pedido.
            $diretivasCache = array_filter(
                array_map('trim', explode(',', (string) $resposta->headers->get('Cache-Control'))),
                fn (string $diretiva): bool => $diretiva !== ''
                    && strtolower($diretiva) !== 'public'
                    && ! str_starts_with(strtolower($diretiva), 's-maxage=')
            );
            $diretivasCache[] = 'private';
            $resposta->headers->set('Cache-Control', implode(', ', array_unique($diretivasCache)));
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

        // Este middleware é anexado ao grupo web: todas as respostas HTML
        // recebem a mesma política, independentemente do nome da rota ou módulo.
        // Assim, novas rotas não ficam acidentalmente fora da proteção CSP.
        if ($nonce !== null) {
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
}
