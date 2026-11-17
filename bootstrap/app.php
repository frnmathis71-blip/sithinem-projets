<?php

use App\Http\Middleware\PreventSpam;
use App\Http\Middleware\SecureTransport;
use App\Providers\AppServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Requests for another Host are refused, so generated links cannot point elsewhere.
        $middleware->trustHosts(at: fn () => AppServiceProvider::trustedHosts(), subdomains: false);
        // After the framework's TrustProxies, so HTTPS seen by a trusted proxy counts as secure.
        $middleware->append(SecureTransport::class);
        $middleware->web(append: [PreventSpam::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['code']);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
