<?php

namespace App\Http\Middleware;

use App\Policies\Concerns\ProjectMembershipCache;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets policies remember project memberships while the request runs, and forgets them when it ends.
 */
class MemoizeProjectAccess
{
    public function __construct(private ProjectMembershipCache $memberships) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $this->memberships->start();

        try {
            return $next($request);
        } finally {
            $this->memberships->stop();
        }
    }
}
