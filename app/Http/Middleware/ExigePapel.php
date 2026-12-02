<?php

namespace App\Http\Middleware;

use App\Enums\Papel;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Uso: ->middleware('papel:admin'). Admin passa sempre ("acessa tudo"); os demais só se
 * o papel estiver na lista. Roda em toda requisição da rota, não só ao abrir a tela.
 */
class ExigePapel
{
    public function handle(Request $request, Closure $next, string ...$papeis): Response
    {
        $usuario = $request->user();

        $permitido = $usuario !== null
            && ($usuario->papel === Papel::Admin || in_array($usuario->papel?->value, $papeis, true));

        abort_unless($permitido, 403, 'Esta tela é só para administradores.');

        return $next($request);
    }
}
