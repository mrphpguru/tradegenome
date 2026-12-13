<?php

use App\Http\Middleware\EnsureSuperAdmin;
use App\Http\Middleware\EstablishMarketContext;
use App\Http\Middleware\PublicSiteOnly;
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
            'super-admin' => EnsureSuperAdmin::class,
        ]);
        // The LIVE composition root. Appended to `web` so every browser request declares which
        // market instant it is examining before any read model runs — the layer below throws
        // rather than assuming "now", so this declaration cannot be skipped.
        $middleware->web(prepend: [
            PublicSiteOnly::class,  // the public server answers the lab only (doc 111 §10)
        ], append: [
            EstablishMarketContext::class,
        ]);
        // The one app (config/app_map.json): the journal is served through a proxy on this machine (tailscale serve,
        // https). Trust it, so links and login redirects keep the app's https address instead of dropping to http.
        $appMap = json_decode((string) @file_get_contents(dirname(__DIR__).'/config/app_map.json'), true) ?: [];
        $middleware->trustProxies(at: array_values(array_filter([$appMap['local_host'] ?? null])));
        // Internal machine-to-machine ingest (sidecar -> Laravel) is shared-secret authed, not CSRF.
        $middleware->validateCsrfTokens(except: ['internal/sentinel/*', 'lab/count']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
