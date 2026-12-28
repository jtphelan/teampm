<?php

use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\MemoizeProjectAccess;
use App\Http\Middleware\NoIndex;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\ThrottlePasswordResetLinkRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            // Webhooks are stateless: no session, cookies or CSRF, just route bindings and a rate limit.
            Route::middleware(['api', 'throttle:60,1'])
                ->group(base_path('routes/webhooks.php'));

            // The public API is stateless too, and kept out of search engines.
            Route::middleware(['api', NoIndex::class])
                ->prefix('api/v1')
                ->group(base_path('routes/api.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            EnsureUserIsActive::class,
            MemoizeProjectAccess::class,
            ThrottlePasswordResetLinkRequests::class,
            SecurityHeaders::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
