<?php

use App\Http\Middleware\CabecalhosDeSeguranca;
use App\Http\Middleware\ExigePapel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias(['papel' => ExigePapel::class]);
        $middleware->web(append: [CabecalhosDeSeguranca::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Envio maior que o post_max_size do servidor: acontece antes da sessão existir, então a resposta é direta.
        $exceptions->render(fn (PostTooLargeException $e) => response(
            '<!doctype html><meta charset="utf-8"><title>Envio grande demais</title><body style="font-family:sans-serif;max-width:36rem;margin:3rem auto;padding:0 1rem">'
            .'<h1>Os arquivos são grandes demais para um envio só</h1><p>Nada foi importado. Envie em partes menores (menos arquivos de cada vez).</p>'
            .'<p><a href="javascript:history.back()">Voltar</a></p>', 413));

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
