<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applies the "password-reset" rate limiter to Fortify's password reset link route (password.email), which Fortify
 * registers without a limiter hook of its own. Every other request passes straight through.
 */
class ThrottlePasswordResetLinkRequests
{
    public function __construct(private ThrottleRequests $throttle) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->routeIs('password.email')) {
            return $next($request);
        }

        return $this->throttle->handle($request, $next, 'password-reset');
    }
}
