<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyPostmarkWebhook
{
    /**
     * Accept only requests carrying the configured Postmark inbound basic-auth credentials. Missing configuration
     * fails closed: every request is refused.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $username = (string) config('services.postmark.inbound.username');
        $password = (string) config('services.postmark.inbound.password');

        // Compare both before deciding, so the response time does not reveal which part was wrong.
        $usernameMatches = hash_equals($username, (string) $request->getUser());
        $passwordMatches = hash_equals($password, (string) $request->getPassword());

        if ($username === '' || $password === '' || ! $usernameMatches || ! $passwordMatches) {
            return response('Unauthorized.', Response::HTTP_UNAUTHORIZED, [
                'WWW-Authenticate' => 'Basic realm="Postmark inbound", charset="UTF-8"',
            ]);
        }

        return $next($request);
    }
}
