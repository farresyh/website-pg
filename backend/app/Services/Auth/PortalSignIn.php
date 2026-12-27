<?php

namespace App\Services\Auth;

use App\Models\AffiliateUser;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * ADR-159 decisions 1 and 2: a reseller's portal sign-in. An ordinary Sanctum
 * token, so every place that ends a sign-in by deleting tokens still does; it
 * only travels in a cookie page scripts cannot read (`UsePortalCookie`), and
 * its expiry moves while it is used.
 */
final class PortalSignIn
{
    public const COOKIE = 'pekangame_portal';

    /** Sent by the portal on every call; another site cannot add it. */
    public const HEADER = 'X-Portal';

    public const TOKEN_NAME = 'portal';

    private const IDLE_DAYS = 2;

    private const MAX_DAYS = 30;

    /** The expiry is written at most this often. */
    private const RENEW_EVERY_MINUTES = 60;

    public static function start(AffiliateUser $user, bool $secure): Cookie
    {
        $token = $user->createToken(self::TOKEN_NAME, ['*'], now()->addDays(self::IDLE_DAYS))->plainTextToken;

        // The cookie outlives the token on purpose: the server alone judges the expiry.
        return self::cookie($token, now()->addDays(self::MAX_DAYS), $secure);
    }

    public static function forget(bool $secure): Cookie
    {
        return self::cookie('', now()->subYear(), $secure);
    }

    /** On every authenticated call (Sanctum's `TokenAuthenticated`). */
    public static function renew(PersonalAccessToken $token): void
    {
        if ($token->name !== self::TOKEN_NAME || $token->expires_at === null) {
            return;
        }

        $until = now()->addDays(self::IDLE_DAYS)->min($token->created_at->copy()->addDays(self::MAX_DAYS));

        if ($token->expires_at->diffInMinutes($until) >= self::RENEW_EVERY_MINUTES) {
            $token->forceFill(['expires_at' => $until])->save();
        }
    }

    private static function cookie(string $value, Carbon $expires, bool $secure): Cookie
    {
        return Cookie::create(self::COOKIE, $value, $expires, '/', null, $secure, true, false, Cookie::SAMESITE_LAX);
    }
}
