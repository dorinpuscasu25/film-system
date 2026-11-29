<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        // Behind Cloudflare / a reverse proxy the client IP arrives in
        // X-Forwarded-For. Only trust it from the proxies listed in
        // TRUSTED_PROXIES (comma separated IPs/CIDRs, or "*" when the app
        // port is reachable ONLY through the proxy); otherwise anyone could
        // spoof their IP and dodge the login rate limits.
        $trustedProxies = array_values(array_filter(array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', '')))));
        if ($trustedProxies !== []) {
            $middleware->trustProxies(at: $trustedProxies === ['*'] ? '*' : $trustedProxies);
        }

        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);

        $middleware->alias([
            'api.token' => \App\Http\Middleware\AuthenticateApiToken::class,
            'admin.panel' => \App\Http\Middleware\EnsureAdminPanelAccess::class,
            'permission' => \App\Http\Middleware\EnsurePermission::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
