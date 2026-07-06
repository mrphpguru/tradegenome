<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'super-admin' => \App\Http\Middleware\EnsureSuperAdmin::class,
        ]);
        // Internal machine-to-machine ingest (sidecar -> Laravel) is shared-secret authed, not CSRF.
        $middleware->validateCsrfTokens(except: ['internal/market-data/*']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
