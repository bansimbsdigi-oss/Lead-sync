<?php

use App\Http\Middleware\IgnoreMethodOverride;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Which proxies are trusted is set below. From them, take only the caller's
        // IP, scheme and port: never the host name, which would let a caller choose
        // the address used in generated links.
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR
            | Request::HEADER_X_FORWARDED_PROTO
            | Request::HEADER_X_FORWARDED_PORT);

        // First, before anything works out the request method.
        $middleware->prepend(IgnoreMethodOverride::class);
    })
    // Read from config: .env is not loaded yet when the middleware is set up above.
    ->booted(fn () => TrustProxies::at(config('app.trusted_proxies')))
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
