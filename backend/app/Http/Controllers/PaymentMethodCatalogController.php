<?php

namespace App\Http\Controllers;

use App\Models\PaymentMethod;
use App\Services\Payment\PaymentSurface;
use App\Services\Region\Region;
use App\Support\StorefrontRegion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Public, guest-callable payment-method listing (ADR-011, same no-auth
 * reasoning as CatalogController/HeroSlideController) — ADR-022's
 * newest addendum, decision 5. Replaces the storefront's hardcoded
 * `PLACEHOLDER_PAYMENT_CHANNELS` (storefront/src/lib/placeholder-
 * data.ts), which was never actually live for either gateway.
 *
 * Deliberately a separate controller from
 * Middleware\PaymentMethodController (admin-only, `admin.role`-gated):
 * mixing a public read path into an admin controller risks a routing
 * mistake exposing admin-only data, same reasoning CatalogController's
 * own doc comment gives for staying separate from GameController.
 *
 * Returns `channel_code`, `label`, `category`, `category_label`,
 * `method_key` and `min_order_minor`, in display order. `gateway` stays
 * internal. `method_key` is the method's name (`tng`, `grab_paylater`),
 * which the storefront maps to its mark (ADR-022 2026-12-11 PayLater
 * addendum, decisions 10–11, revising decision 5 of the multi-gateway
 * review addendum).
 *
 * `?surface=` (ADR-022 2026-12-04 addendum, decision 14) names where the
 * list is shown: storefront (the default), membership or reseller_topup.
 * `?currency=` (ADR-154 2026-12-14 addendum, decision 4) names the charge
 * currency, MYR by default; each method then carries its fee and limits,
 * so the customer sees the fee at selection (decision 19).
 */
class PaymentMethodCatalogController extends Controller
{
    /** ADR-014: same 60s TTL/invalidate-on-write discipline as CatalogController/HeroSlideController. */
    private const CACHE_TTL_SECONDS = 60;

    private const CACHE_KEY = 'catalog.public.payment_methods';

    public function index(Request $request, StorefrontRegion $region): JsonResponse
    {
        $surface = PaymentSurface::tryFrom((string) $request->query('surface', PaymentSurface::Storefront->value));
        if ($surface === null) {
            return response()->json(['message' => 'Unknown surface.'], 422);
        }

        // ADR-154 2026-12-16 PR 7 addendum, point 5: the request's region picks the currency, never
        // the client, so the picker and checkout cannot disagree. A wallet top-up is Malaysia's (decision 5).
        $currency = $surface === PaymentSurface::ResellerTopup ? Region::MY->currency() : $region->currency();

        $channels = Cache::remember(
            self::CACHE_KEY.'.'.$surface->value.'.'.$currency,
            self::CACHE_TTL_SECONDS,
            // Plain arrays only, never a raw Eloquent Collection/Model —
            // this app's `database` cache store corrupts a cached value
            // that still has real objects nested inside it on the next
            // read (see CatalogController's/HeroSlideController's own
            // doc comments for the full story).
            fn () => PaymentMethod::query()
                ->offered($surface, $currency)
                ->get()
                ->map(fn (PaymentMethod $method) => [
                    'channel_code' => $method->channel_code,
                    'label' => $method->label,
                    'category' => $method->category,
                    'category_label' => $method->category_label,
                    'method_key' => $method->method_key,
                    'currency' => $method->currency,
                    'min_order_minor' => $method->min_order_minor,
                    'max_order_minor' => $method->max_order_minor,
                    'fee' => [
                        'percentage_rate' => (float) $method->percentage_rate,
                        'flat_fee_minor' => $method->flat_fee_minor,
                        'min_fee_minor' => $method->min_fee_minor,
                        'bands' => $method->fee_bands ?? [],
                    ],
                ])
                ->all(),
        );

        return response()->json($channels);
    }

    public static function forgetCache(): void
    {
        foreach (PaymentSurface::cases() as $surface) {
            foreach (Region::cases() as $region) {
                Cache::forget(self::CACHE_KEY.'.'.$surface->value.'.'.$region->currency());
            }
        }
        // ADR-154 2026-12-17 addendum (sold in): a method's switches decide which
        // plans are sold, so the membership lists and member prices go too.
        // This also purges the storefront (ADR-071 PR2).
        CatalogController::forgetPackagesCacheForMembership();
    }
}
