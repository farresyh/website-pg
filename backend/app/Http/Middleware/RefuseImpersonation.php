<?php

namespace App\Http\Middleware;

use App\Models\AffiliateImpersonationSession;
use App\Models\AffiliateUser;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ADR-159 2026-12-29 addendum: on a portal route only the account's own login
 * may use. An admin impersonating it (RES-4) is refused before a code is asked
 * for, so impersonating never emails the affiliate one. Keyed on the session
 * row, not the token's ability list, like `Affiliate\ImpersonationController`.
 */
class RefuseImpersonation
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $signIn = $user instanceof AffiliateUser ? $user->currentAccessToken() : null;

        if ($signIn !== null && AffiliateImpersonationSession::query()->where('personal_access_token_id', $signIn->getKey())->exists()) {
            return response()->json([
                'code' => 'impersonating',
                'message' => 'Only the affiliate can do this, from their own sign-in.',
            ], 403);
        }

        return $next($request);
    }
}
