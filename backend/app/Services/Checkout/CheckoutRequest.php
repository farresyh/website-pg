<?php

namespace App\Services\Checkout;

use App\Services\Campaign\PromoCustomer;
use App\Services\Joki\JokiPurchase;
use App\Services\NightMarket\NightMarketOffer;
use App\Services\Pricing\PaymentMethodFeeConfig;
use App\Services\Region\Region;
use App\Support\CustomerPhone;

/**
 * Inputs CheckoutService needs to create an Order + payment request.
 * game_id/package_id/supplier_id/affiliate_id/supplier_product_ref are
 * accepted as already-resolved values — the Game/Package/Affiliate
 * models don't exist yet, so resolving them from a catalog is the
 * caller's problem for now, not this service's.
 */
final class CheckoutRequest
{
    public function __construct(
        public readonly string $customerEmail,
        public readonly string $customerName,
        // ADR-116 2026-12-13 addendum: read once, in the country the customer chose.
        public readonly ?CustomerPhone $customerPhone,
        public readonly string $playerId,
        public readonly ?string $serverId,
        public readonly int $costPriceSen,
        public readonly int $standardSellingPriceSen,
        public readonly float $packageMarkupPercent,
        public readonly float $affiliateMarkupPct,
        public readonly PaymentMethodFeeConfig $paymentFeeConfig,
        public readonly string $paymentMethod,
        public readonly string $paymentGateway,
        public readonly string $channelCode,
        public readonly string $idempotencyKey,
        public readonly array $channelProperties = [],
        public readonly ?string $voucherCode = null,
        public readonly ?string $supplierProductRef = null,
        public readonly ?int $gameId = null,
        public readonly ?int $packageId = null,
        public readonly ?int $supplierId = null,
        public readonly ?int $affiliateId = null,
        public readonly ?int $membershipId = null,
        // ADR-060 PR-4c: the `Host`-resolved storefront brand's active
        // wholesale-tier markup (`Affiliate::storefrontPriceTerms()`).
        // Null (the default) means the primary brand / no tier / a lapsed
        // tier — priced exactly as the plain guest chain.
        public readonly ?float $tierMarkupPct = null,
        // Item 63: what a replay of idempotencyKey must match.
        public readonly ?string $idempotencyPayloadHash = null,
        // ADR-125 decision 41: a login game's form, stored with the order.
        public readonly ?LoginCredentials $credentials = null,
        // ADR-125 decisions 35/37: false prices the order as a guest's (no
        // member price, no quota) while `membershipId` still binds the
        // order to the member's email (ADR-068 decision 16).
        public readonly bool $memberPricingApplies = true,
        // ADR-126: a joki order's purchase. Its Fixed pricing replaces the
        // storefront chain; the cost/markup fields above are not read.
        public readonly ?JokiPurchase $joki = null,
        // ADR-118 V5/V6: the KOL promo code typed (if any), and who is buying,
        // for the new-customer rule and the order's campaign attribution.
        public readonly ?string $promoCode = null,
        public readonly ?PromoCustomer $promoCustomer = null,
        // ADR-141 decision 15: a Night Market card, already checked by NightMarketCheckout.
        // Never alongside a promo code (decision 17, refused before this is built).
        public readonly ?NightMarketOffer $nightMarket = null,
        // ADR-154 PR 4b: the region the order is priced and charged in. Every
        // caller is Malaysian until the region routes open (PR 7).
        public readonly Region $region = Region::MY,
    ) {}
}
