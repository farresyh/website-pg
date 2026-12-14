<?php

namespace App\Http\Controllers;

use App\Http\Requests\Voucher\PreviewVoucherRequest;
use App\Models\Game;
use App\Models\Package;
use App\Services\Campaign\InvalidPromoCodeException;
use App\Services\Campaign\PromoCustomer;
use App\Services\Checkout\CheckoutService;
use App\Services\Joki\JokiCheckoutService;
use App\Services\Payment\Charge;
use App\Services\Voucher\InvalidVoucherException;
use App\Support\Money;
use App\Support\PhoneNumber;
use App\Support\StorefrontBrand;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

/**
 * ADR-024 decision #1's "Apply" button — public, guest-checkout
 * endpoint (ADR-011, same as CatalogController/CheckoutController),
 * read-only: never locks or mutates a Voucher's `remaining` balance,
 * that only ever happens later inside the real
 * `POST /api/checkout` (CheckoutService::initiate()'s own call to
 * VoucherService::redeem()). Exists purely so the storefront can show
 * an accurate new total before the customer commits to anything.
 *
 * Priced by CheckoutService::previewTotal(), the path checkout itself
 * prices with (ADR-154 2026-12-14 addendum, decision 1): from the stored
 * Package rows against the `Host`-resolved brand's tier and markup, never
 * trusted from the client (ORD-9), on the Standard basis (no member price,
 * no card: the Apply button runs before either is known), with the promo
 * applied first (ADR-118 V7) and no payment method yet.
 */
class VoucherPreviewController extends Controller
{
    public function __construct(
        private readonly CheckoutService $checkout,
        private readonly StorefrontBrand $storefrontBrand,
        private readonly JokiCheckoutService $jokiCheckout,
    ) {}

    public function store(PreviewVoucherRequest $request): JsonResponse
    {
        $data = $request->validated();
        // ADR-116 2026-12-13 addendum: the number as read in its country, only to match an owner.
        $phone = PhoneNumber::canonical($data['customer_phone'] ?? null, $data['customer_phone_country'] ?? null);

        $game = Game::query()->findOrFail($data['game_id']);
        $package = Package::query()->findOrFail($data['package_id']);

        if ($package->game_id !== $game->id) {
            throw ValidationException::withMessages([
                'package_id' => ['This package does not belong to the selected game.'],
            ]);
        }

        $brand = $this->storefrontBrand->get();
        $terms = $brand->storefrontPriceTerms();
        $promoCode = filled($data['promo_code'] ?? null) ? $data['promo_code'] : null;

        try {
            $preview = $this->checkout->previewTotal(
                costPriceSen: $package->cost_price,
                standardSellingPriceSen: $package->standard_selling_price,
                packageMarkupPercent: (float) $package->markup_percent,
                affiliateMarkupPct: $terms['markup'],
                paymentFeeConfig: null,
                membershipId: null,
                voucherCode: $data['voucher_code'],
                customerEmail: $data['customer_email'],
                customerPhoneMsisdn: $phone,
                tierMarkupPct: $terms['tier'],
                affiliateId: $brand->id,
                // ADR-126 F1: a joki package's own price is never read; the climb is priced by JokiCheckoutService.
                pricing: $game->is_joki ? $this->jokiCheckout->resolve($package, (array) ($data['joki'] ?? []), $brand)->pricing : null,
                promoCode: $promoCode,
                promoCustomer: $promoCode === null ? null : PromoCustomer::at($game, $data['customer_email'], $phone, $data['player_id'], $data['server_id'] ?? null),
            );
        } catch (InvalidPromoCodeException $e) {
            throw ValidationException::withMessages(['promo_code' => [$e->getMessage()]]);
        } catch (InvalidVoucherException) {
            throw ValidationException::withMessages([
                'voucher_code' => ['This voucher code is not valid for this order.'],
            ]);
        }

        return response()->json([
            // After the promo: what the voucher is capped at (ADR-118 V7).
            'selling_price' => $preview->sellingPriceMinor - $preview->promoDiscountMinor,
            'discount' => $preview->voucherDiscountMinor,
            'remaining_after' => $preview->voucherRemainingAfterMinor,
            // ADR-154 2026-12-14 4c addendum, decision 2: the same amounts as money objects.
            'selling_price_money' => Money::json(new Charge($preview->currency, $preview->sellingPriceMinor - $preview->promoDiscountMinor)),
            'discount_money' => Money::json(new Charge($preview->currency, $preview->voucherDiscountMinor)),
            'remaining_after_money' => $preview->voucherRemainingAfterMinor === null ? null : Money::json(new Charge($preview->currency, $preview->voucherRemainingAfterMinor)),
        ]);
    }
}
