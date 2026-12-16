<?php

namespace App\Http\Middleware;

use App\Services\Region\Region;
use App\Support\StorefrontBrand;
use App\Support\StorefrontHost;
use App\Support\StorefrontRegion;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ADR-060 (2026-09-06 "domain lifecycle" addendum, section B/D/G):
 * resolves which affiliate brand a public storefront request belongs to.
 *
 * The storefront (`storefront/` on Vercel) calls `api.pekangame.space`
 * directly — from SSR and from the browser — so the visitor's own domain
 * (`shop.acme.com`) never arrives as the HTTP `Host`. The storefront
 * forwards it in `X-Storefront-Host` instead (PR-3 wires the frontend
 * side; PR-2 is the backend half).
 *
 * Trust model (addendum section B): the header is spoofable, but a brand
 * only controls branding display, catalog visibility, and markup — and a
 * third-party affiliate's price is always >= the primary's (they add
 * margin on top), so there is no price arbitrage. Worst case is a
 * mis-attributed `affiliate_id` on an order, which grieves an affiliate's
 * margin for no attacker gain. A future hardening (signed header / trust
 * only the Vercel egress) can tighten this without touching the resolver.
 *
 *  - no header                    → nothing set; `StorefrontBrand::get()`
 *                                   lazily falls back to `Affiliate::primary()`
 *                                   (non-storefront callers, console, tests).
 *  - header in `primary_hosts` (or the host of `STOREFRONT_URL`) → `Affiliate::primary()`, no DB lookup.
 *                                   Our own apex/`www` (and `localhost` in
 *                                   dev / E2E) are deploy config
 *                                   (`STOREFRONT_PRIMARY_HOSTS`), never rows
 *                                   in `affiliate_domains` — "our infra
 *                                   hostnames are config; customer domains
 *                                   are data" (PR-3 addendum).
 *  - header, active `affiliate_domains` row → that brand (with
 *                                   `subscription.tier` eager-loaded for
 *                                   PR-4 pricing).
 *  - header, unknown / suspended / deactivated / soft-deleted → 404. Never
 *                                   serve one brand's storefront under an
 *                                   unrecognised host (decision 2).
 */
class ResolveStorefrontBrand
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
        // Persistent-worker safety: never inherit the previous request's
        // brand (Octane, sequential test requests).
        $this->brand->clear();
        $this->region->clear();

        $header = $request->header('X-Storefront-Host');

        if (StorefrontHost::normalise($header) === null) {
            return $this->withRegion($request, $next);
        }

        // One host → brand rule, shared with every WhatsApp opt-in (ADR-068 2026-11-29 addendum, decision 12).
        $resolved = StorefrontHost::resolve($header);

        if ($resolved === null) {
            // A coded body so the storefront `proxy.ts` (ADR-060 PR-5)
            // can tell "unknown storefront host" apart from any other
            // 404 and show its hard "store unavailable" page.
            abort(response()->json([
                'code' => 'unknown_storefront_host',
                'message' => 'This storefront address is not recognised.',
            ], 404));
        }

        // The primary brand's own hostnames are deploy config, not rows: no
        // hostname passed, so `StorefrontBrand::url()` falls back to
        // `STOREFRONT_URL`, the primary brand's own canonical origin.
        if ($resolved->domain === null) {
            $this->brand->set($resolved->brand);

            return $this->withRegion($request, $next);
        }

        // ADR-131: whether CHIP has approved this domain for payments rides with the brand.
        $this->brand->set($resolved->brand, $resolved->host, $resolved->domain->paymentsApproved());

        return $this->withRegion($request, $next);
    }

    /**
     * ADR-154 2026-12-16 PR 7 addendum, point 1: `X-Storefront-Region` once
     * the brand is known. No header is Malaysia; a region the brand does not
     * sell in is a coded 404, which the storefront's `proxy.ts` reads.
     *
     * @param  Closure(Request): (Response)  $next
     */
    private function withRegion(Request $request, Closure $next): Response
    {
        $code = strtoupper(trim((string) $request->header('X-Storefront-Region')));
        $region = $code === '' ? Region::MY : Region::tryFrom($code);

        // Malaysia is every brand's, so it needs no brand lookup.
        if ($region === null || ($region !== Region::MY && ! $this->brand->get()->sellsIn($region))) {
            abort(response()->json([
                'code' => 'unknown_storefront_region',
                'message' => 'This store does not sell in that region.',
            ], 404));
        }

        $this->region->set($region);

        return $next($request);
    }
}
