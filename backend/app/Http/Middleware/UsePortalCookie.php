<?php

namespace App\Http\Middleware;

use App\Services\Auth\PortalSignIn;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ADR-159 decision 2: hands Sanctum the portal token its cookie carries. Only
 * for a call from the portal's own origin that carries the portal header:
 * a page elsewhere can make a browser send the cookie, but not both of these.
 * An explicit bearer token (an affiliate, an impersonation) always wins.
 */
class UsePortalCookie
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->cookies->get(PortalSignIn::COOKIE);

        if (is_string($token) && $token !== '' && $request->bearerToken() === null && self::fromPortal($request)) {
            $request->headers->set('Authorization', 'Bearer '.$token);
        }

        return $next($request);
    }

    public static function fromPortal(Request $request): bool
    {
        return $request->headers->has(PortalSignIn::HEADER)
            && in_array($request->headers->get('Origin'), (array) config('cors.portal_origins', []), true);
    }
}
