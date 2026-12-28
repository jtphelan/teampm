<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets only active admins use the MCP server. It runs after auth:api, so the user is the owner of a valid OAuth token;
 * a deactivated admin's token stops working at once, and a client's or subcontractor's token never works.
 */
class EnsureMcpAccess
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || ! $user->isActive() || ! $user->isAdmin()) {
            return response()->json(['message' => __('Only TeamPM admins can connect Claude.')], Response::HTTP_FORBIDDEN);
        }

        return $next($request);
    }
}
