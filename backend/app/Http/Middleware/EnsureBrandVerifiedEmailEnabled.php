<?php

namespace App\Http\Middleware;

use App\Models\PlatformSettings;
use App\Support\StorefrontBrand;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ADR-141 decision 2: the neutral "verified email" seam. The email + OTP
 * session (ADR-027) is open on a brand with Membership OR Night Market, so a
 * non-member can verify for Night Market. Applied to the OTP send and verify
 * routes; the rest of the /membership surface stays behind
 * EnsureBrandMembershipEnabled. Pinned ahead of the throttle like that gate,
 * so a brand with neither fails fast.
 */
class EnsureBrandVerifiedEmailEnabled
{
    public function __construct(private readonly StorefrontBrand $brand) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $brand = $this->brand->get();
        $settings = PlatformSettings::current();

        if (! $brand->membershipEnabledEffective($settings) && ! $brand->nightMarketEnabledEffective($settings)) {
            return response()->json(['message' => 'Email verification is not available.'], 403);
        }

        return $next($request);
    }
}
