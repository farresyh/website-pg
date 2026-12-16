<?php

namespace App\Http\Middleware;

use App\Services\Region\RegionalProduct;
use App\Support\StorefrontBrand;
use App\Support\StorefrontRegion;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ADR-126 addendum decision 1: the gate on the `/joki` page's endpoints,
 * like EnsureBrandMembershipEnabled. 403 unless the `Host`-resolved brand
 * may sell joki (`Affiliate::jokiEnabledEffective()`: an owned brand with
 * its own switch and the global one on). Checkout re-checks the same rule
 * in JokiCheckoutService.
 */
class EnsureBrandJokiEnabled
{
    public function __construct(
        private readonly StorefrontBrand $brand,
        private readonly StorefrontRegion $region,
    ) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // ADR-154 decision 4: joki is Malaysia's (2026-12-16 PR 7 addendum, point 7).
        if (! $this->brand->get()->jokiEnabledEffective() || ! $this->region->region()->sells(RegionalProduct::Joki)) {
            return response()->json(['message' => 'Joki is not available on this store.'], 403);
        }

        return $next($request);
    }
}
