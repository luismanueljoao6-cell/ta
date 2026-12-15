<?php

namespace Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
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
        $resposta = $next($request);

        if (! config('core.seguranca.cabecalhos', true)) {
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

        // Este middleware é anexado ao grupo web: todas as respostas HTML
        // recebem a mesma política, independentemente do nome da rota ou módulo.
        // Assim, novas rotas não ficam acidentalmente fora da proteção CSP.
        $modoCsp = config('core.seguranca.csp_modo', 'report-only');
        if (! in_array($modoCsp, ['off', 'report-only', 'enforce'], true)) {
            $modoCsp = 'report-only';
        }

        if (in_array($modoCsp, ['report-only', 'enforce'], true)) {
            $politica = implode('; ', [
                "default-src 'self'",
                "base-uri 'self'",
                "form-action 'self'",
                "frame-ancestors 'self'",
                "object-src 'none'",
                "script-src 'self'",
                "style-src 'self' https://fonts.bunny.net",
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
