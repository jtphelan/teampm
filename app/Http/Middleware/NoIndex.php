<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps the public submission pages and API out of search engines: an X-Robots-Tag header on every response, and a
 * flag that makes the page head add a robots meta tag. robots.txt deliberately doesn't list these paths, because that
 * would advertise them and stop crawlers from ever seeing the noindex.
 */
class NoIndex
{
    public const string HEADER_VALUE = 'noindex, nofollow, noarchive';

    /**
     * The request attribute that tells the page head to add the robots meta tag.
     */
    public const string ATTRIBUTE = 'noindex';

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set(self::ATTRIBUTE, true);

        $response = $next($request);
        $response->headers->set('X-Robots-Tag', self::HEADER_VALUE);

        return $response;
    }
}
