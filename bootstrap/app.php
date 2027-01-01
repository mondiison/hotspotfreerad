<?php

use App\Http\Middleware\EnsurePasswordIsChanged;
use App\Http\Middleware\EnsurePlatformTwoFactorIsEnabled;
use App\Http\Middleware\EnsureTenantTwoFactorIsEnabled;
use App\Http\Middleware\SetUserLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::middleware('api')
                ->prefix('api/customer')
                ->group(__DIR__.'/../routes/api_customer.php');

            Route::middleware('api')
                ->prefix('api/client')
                ->group(__DIR__.'/../routes/api_client.php');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Security audit (2026-12-12): this used to be `at: '*'` -- trusting
        // EVERY incoming connection's own X-Forwarded-For header, including
        // a request that reaches the app directly from the open internet
        // with no real proxy in front of it at all. That's not a hardening
        // no-op; it's a live spoofing vector -- anyone could set their own
        // X-Forwarded-For and have Laravel (and therefore SecurityActivity
        // logs, IP-based rate limiting, and anything else keyed on
        // $request->ip()) believe whatever IP they claim. The documented
        // production deployment (docs/raspberry-pi-deployment.md) always
        // puts Nginx in front of PHP-FPM on the SAME host over a unix
        // socket -- the only "proxy" that ever legitimately sits between a
        // real client and this app is that local Nginx, which Laravel sees
        // arriving from loopback. TRUSTED_PROXIES (comma-separated IPs/
        // CIDRs, or the literal '*' to restore the old behavior) lets a
        // future reverse proxy/CDN topology override this without a code
        // change, but the safe-by-default is loopback only.
        $trustedProxies = (string) env('TRUSTED_PROXIES', '127.0.0.1,::1');

        $middleware->trustProxies(at: $trustedProxies === '*' ? '*' : explode(',', $trustedProxies), headers: Request::HEADER_X_FORWARDED_FOR
            | Request::HEADER_X_FORWARDED_HOST
            | Request::HEADER_X_FORWARDED_PORT
            | Request::HEADER_X_FORWARDED_PROTO);

        $middleware->web(append: [
            SetUserLocale::class,
            EnsurePasswordIsChanged::class,
            EnsurePlatformTwoFactorIsEnabled::class,
            EnsureTenantTwoFactorIsEnabled::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
