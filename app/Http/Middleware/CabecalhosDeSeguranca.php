<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Cabeçalhos defensivos: as telas trazem nome de paciente e não devem ser emolduradas, indexadas nem guardadas em cache. */
class CabecalhosDeSeguranca
{
    public function handle(Request $request, Closure $next): Response
    {
        $resposta = $next($request);
        $cabecalhos = $resposta->headers;
        $cabecalhos->set('X-Frame-Options', 'DENY');
        $cabecalhos->set('X-Content-Type-Options', 'nosniff');
        $cabecalhos->set('Referrer-Policy', 'same-origin');
        $cabecalhos->set('X-Robots-Tag', 'noindex, nofollow');
        $cabecalhos->set('Cache-Control', 'no-store, private');
        if ($request->isSecure()) {
            $cabecalhos->set('Strict-Transport-Security', 'max-age=31536000');
        }
        if (! headers_sent()) {
            header_remove('X-Powered-By');
        }

        return $resposta;
    }
}
