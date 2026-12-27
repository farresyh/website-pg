<?php

namespace App\Services\Membership;

use App\Models\MembershipOtpCode;
use App\Support\OneTimeCode;

/**
 * ADR-027's 2026-08-29 addendum, decisions 23/26/27: identity
 * verification is a 6-digit code, hashed at rest, expiring in 10
 * minutes, locked out after 5 wrong attempts on the same code — a
 * second, independent anti-abuse layer from decision 26's
 * per-email request throttle (that limits how often a code can be
 * *requested*; this limits how many times one can be *guessed*).
 */
final class OtpService
{
    public function generate(int $affiliateId, string $email): string
    {
        return OneTimeCode::issue(MembershipOtpCode::query(), ['affiliate_id' => $affiliateId, 'email' => $email]);
    }

    /**
     * ADR-061 decision 5: a code is only valid on the brand that issued
     * it — `affiliate_id` is part of the match, never trusted from the
     * client (the caller resolves it from the storefront `Host`, the
     * primary brand for now).
     */
    public function verify(int $affiliateId, string $email, string $code): bool
    {
        return OneTimeCode::redeem(MembershipOtpCode::query(), ['affiliate_id' => $affiliateId, 'email' => $email], $code);
    }
}
