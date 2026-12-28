<?php

namespace App\Services\Order;

use App\Services\Checkout\LoginCredentials;
use App\Services\Joki\JokiPurchase;
use App\Services\Pricing\PricingResolution;
use App\Services\Sandbox\SandboxScenario;
use App\Support\CustomerPhone;
use DateTimeInterface;
use LogicException;

/**
 * Everything OrderFactory needs to write one `orders` row — a
 * PricingResolution (every price / profit / basis / membership value,
 * ADR-060 PR-1) plus the non-pricing fields each channel resolves for
 * itself (customer, player, catalog refs, payment state, channel).
 *
 * ADR-060 PR-4a: the single input type for the single order-creation
 * seam. CheckoutService and ResellerOrderPlacementService each build one
 * of these; nothing else constructs an `Order` on a money path.
 *
 * All amounts are integer sen.
 */
final readonly class OrderDraft
{
    /**
     * @param  string  $paymentMethod  the PaymentMethod category for a storefront
     *                                 order, the literal `'wallet'` for a reseller-wallet order.
     */
    public function __construct(
        public PricingResolution $pricing,
        public string $idempotencyKey,
        public string $customerEmail,
        public string $customerName,
        // ADR-116 2026-12-13 addendum: as typed and as read, written together.
        public ?CustomerPhone $customerPhone,
        public string $playerId,
        public ?string $serverId,
        public ?int $affiliateId,
        public PaymentStatus $paymentStatus,
        public ?DateTimeInterface $paidAt,
        public string $paymentMethod,
        // ADR-104 R16: required, so every order-creating channel names its door.
        public PlacedVia $placedVia,
        public ?int $gameId = null,
        public ?int $packageId = null,
        public ?int $supplierId = null,
        public ?string $supplierProductRef = null,
        public ?int $walletResellerId = null,
        // ADR-084 PR-1 decision 5, extended to the storefront (item 63):
        // null only for the Bot channel and pre-hash orders.
        public ?string $idempotencyPayloadHash = null,
        public ?int $voucherId = null,
        public int $voucherDiscountSen = 0,
        public int $transactionFeeSen = 0,
        public ?int $finalAmountSen = null,
        // `orders.affiliate_markup_pct` is NOT NULL default 0 — a
        // reseller-wallet order layers no affiliate margin, so it stays 0.
        public float $affiliateMarkupPct = 0.0,
        public ?string $paymentGateway = null,
        public ?string $channelCode = null,
        public DeliveryStatus $deliveryStatus = DeliveryStatus::NotStarted,
        // ADR-160 decision 1: set = a test order, whose `sandbox_orders` row is
        // written in the same transaction as the order INSERT.
        public ?SandboxScenario $scenario = null,
        // ADR-125 decision 41: a login order's credential row, written in
        // the same transaction as the order INSERT.
        public ?LoginCredentials $credentials = null,
        // ADR-126 decision 1: a joki order's `joki_orders` row, written in
        // the same transaction as the order INSERT.
        public ?JokiPurchase $joki = null,
        // ADR-118 R1/V6: `pricing` is already after the promo; these record it.
        public ?int $promoCodeId = null,
        public int $promoDiscountSen = 0,
        public ?int $attributedPromoCodeId = null,
        // ADR-154 decision 12: a foreign order's charge set; null = a Malaysian order, charged its MYR book.
        public ?OrderCharge $charge = null,
    ) {
        // ADR-154 decision 5: a reseller's wallet is MYR, so a wallet order is never charged in another currency.
        if ($charge !== null && $walletResellerId !== null) {
            throw new LogicException("A reseller wallet order is MYR only; got a {$charge->currency} charge.");
        }
    }

    /**
     * The amount actually charged — explicit `finalAmountSen` when the
     * caller computed one (storefront: selling − voucher + fee), else the
     * selling price itself (reseller-wallet: no voucher, no fee).
     */
    public function resolvedFinalAmountSen(): int
    {
        return $this->finalAmountSen ?? $this->pricing->sellingPriceSen;
    }
}
