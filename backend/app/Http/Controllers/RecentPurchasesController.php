<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\PlatformSettings;
use App\Services\Order\DeliveryStatus;
use App\Support\StorefrontBrand;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

/**
 * ADR-141 decision 34 (2026-11-27 addendum): the storefront's recent-purchases
 * ticker. A brand's latest real Delivered orders, newest first, as game,
 * package and delivery time only — never a name, contact, player ID or order
 * number. Never invented: a brand with no Delivered order gets an empty list
 * and the storefront hides the ticker. No age cut-off (founder, 2026-11-27):
 * when sales are quiet the last orders stay, with their real time.
 *
 * Scope: the brand's own storefront orders (`forStorefrontBrand`), minus
 * reseller-wallet orders (they carry the primary's `affiliate_id`, ADR-073
 * decision 5, so bulk buys would otherwise show) and test orders.
 */
class RecentPurchasesController extends Controller
{
    private const LIMIT = 10;

    private const CACHE_TTL_SECONDS = 60;

    public function index(StorefrontBrand $brand): JsonResponse
    {
        // Read before the cache, so turning the switch off takes effect at once.
        if (! PlatformSettings::current()->recent_purchases_ticker_enabled) {
            return response()->json([]);
        }

        $affiliate = $brand->get();

        $items = Cache::remember(
            "catalog.recent_purchases.{$affiliate->id}",
            self::CACHE_TTL_SECONDS,
            fn () => Order::query()
                ->forStorefrontBrand($affiliate)
                ->whereNull('wallet_reseller_id')
                ->where('is_test', false)
                ->where('delivery_status', DeliveryStatus::Delivered->value)
                ->whereNotNull('delivered_at')
                ->with(['game:id,name', 'package:id,name'])
                ->orderByDesc('delivered_at')
                ->limit(self::LIMIT)
                ->get(['id', 'game_id', 'package_id', 'delivered_at'])
                ->filter(fn (Order $o) => $o->game !== null && $o->package !== null)
                ->map(fn (Order $o) => [
                    'game_name' => $o->game->name,
                    'package_name' => $o->package->name,
                    'delivered_at' => $o->delivered_at->toISOString(),
                ])
                ->values()
                ->all(),
        );

        return response()->json($items);
    }
}
