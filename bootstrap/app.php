<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->alias([
            'role' => \App\Http\Middleware\EnsureUserHasRole::class,
            // Root: solo lectura en el levantamiento de las casas de la Red
            'solo-lectura-red' => \App\Http\Middleware\SoloLecturaRootRed::class,
        ]);
        // Agente Market: las cuentas de Agente Solutions (roles 1-3) no usan esta API
        $middleware->appendToGroup('api', \App\Http\Middleware\SoloCuentasMercado::class);
        // Técnicos nuevos de la red: solo "completar perfil" hasta que Admin/Root los apruebe
        $middleware->appendToGroup('api', \App\Http\Middleware\EnsureTecnicoValidado::class);
        // Técnico que quedó sin cuadrilla: solo "unirme a otra cuadrilla" o "pedir ser independiente"
        $middleware->appendToGroup('api', \App\Http\Middleware\EnsureConCuadrilla::class);
    })
    ->withExceptions(function (Exceptions $exceptions) {

        $exceptions->shouldRenderJsonWhen(function (Request $request, Throwable $e) {
            if ($request->is('api/*')) {
                return true;
            }

            return $request->expectsJson();
        });
    })->create();