<?php

namespace App\Http\Controllers;

use App\Services\Region\RegionalProduct;
use App\Services\Reseller\PublicResellerPriceListService;
use App\Support\StorefrontBrand;
use App\Support\StorefrontRegion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ADR-091: the public Reseller Price List page's backend. Guest-callable
 * (ADR-011's trust model, same as CatalogController/PaymentMethodCatalog
 * Controller) — sits under the `catalog` prefix's `storefront.brand`
 * group so `X-Storefront-Host` resolves which brand is asking, but the
 * only thing that resolution is used for here is the `is_owned` check:
 * unlike catalog/pricing, this page's content is platform-wide, not
 * per-brand (`reseller_tiers` isn't an affiliate concept).
 *
 * Deliberately a separate controller from `Admin\ResellerTierController`
 * — same reasoning `PaymentMethodCatalogController`'s own doc comment
 * gives for staying apart from its admin-only counterpart.
 */
class PublicResellerPriceListController extends Controller
{
    public function __construct(
        private readonly StorefrontBrand $brand,
        private readonly PublicResellerPriceListService $service,
        private readonly StorefrontRegion $region,
    ) {}

    public function index(Request $request): JsonResponse
    {
        // ADR-154 decision 5: the reseller price list is Malaysia's (2026-12-16 PR 7 addendum, point 7).
        if (! $this->brand->get()->is_owned || ! $this->region->region()->sells(RegionalProduct::ResellerPriceList)) {
            // Same empty-array-means-off contract as MembershipController::
            // plans() — no 404 special case, the frontend just renders
            // "no page" for this shape.
            return response()->json(['tiers' => [], 'groups' => []]);
        }

        // ADR-091 2026-11-01, decision 6: the layout and sitemap only ask
        // "is the page on", so they take the tiers without the rows.
        return response()->json($request->boolean('summary') ? $this->service->summary() : $this->service->build());
    }
}
