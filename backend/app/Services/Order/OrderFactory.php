<?php

namespace App\Services\Order;

use App\Models\JokiOrder;
use App\Models\Order;
use App\Models\OrderCredential;
use App\Models\Package;
use App\Models\SandboxOrder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * ADR-060 PR-4a: the one place an `orders` row is written on a money
 * path. Before this, `Order::query()->create([...])` was hand-built in
 * CheckoutService and ResellerOrderPlacementService (and the sandbox
 * tool) with divergent column sets and each its own copy of the
 * unique-constraint catch — a fourth channel (ADR-060 affiliate
 * storefront) would have deepened that. Every caller now hands an
 * OrderDraft to `create()` and gets back a persisted Order or a
 * DuplicateOrderException.
 *
 * Deliberately narrow — it owns the row shape and the `23000` catch,
 * nothing else. The payment leg and the FulfillOrderJob dispatch stay in
 * the calling service: a storefront checkout (create → maybe gateway →
 * Pending) and a wallet order (create → debit → Paid → fulfil inside one
 * transaction) are genuinely different orchestrations and merging them
 * would recreate the coupling this split removes.
 *
 * Not to be confused with `Database\Factories\OrderFactory`, the Eloquent
 * test factory — this is the production write seam.
 */
final class OrderFactory
{
    public function __construct(private readonly OrderNumberService $orderNumbers) {}

    /**
     * @throws DuplicateOrderException when the INSERT hits a unique
     *                                 constraint (the `checkout_idempotency_key` index in practice).
     *                                 Any other database error — a genuine NOT NULL / FK violation,
     *                                 a connection failure — propagates unchanged as a QueryException,
     *                                 loudly, rather than being mistaken for a duplicate.
     */
    public function create(OrderDraft $draft): Order
    {
        if ($draft->credentials === null && $draft->joki === null && $draft->scenario === null) {
            return $this->insert($draft);
        }

        // ADR-125 decision 41: a login order never exists without its
        // login, even for a full-voucher order that turns Paid and
        // dispatches fulfilment straight after this returns. ADR-126
        // decision 1: nor a joki order without what it bought.
        return DB::transaction(function () use ($draft) {
            $order = $this->insert($draft);

            if ($draft->scenario !== null) {
                SandboxOrder::query()->create(['order_id' => $order->id, 'scenario' => $draft->scenario]);
            }

            if ($draft->joki !== null) {
                JokiOrder::query()->create($draft->joki->orderRow($order->id));
            }

            $credentials = $draft->credentials;
            if ($credentials === null) {
                return $order;
            }

            $now = now();

            OrderCredential::query()->create([
                'order_id' => $order->id,
                'fields' => $credentials->fields,
                'secret_fields' => $credentials->secretFields,
                'secrets' => $credentials->secrets,
                'secrets_set_at' => $now,
                'secrets_expire_at' => OrderCredential::expiryFor($order, $now),
                'consented_at' => now(),
                'consent_text' => $credentials->consentText,
            ]);

            return $order;
        });
    }

    private function insert(OrderDraft $draft): Order
    {
        // ADR-104 2026-11-03 addendum: what the customer bought, frozen here.
        $package = $draft->packageId !== null ? Package::query()->find($draft->packageId) : null;

        try {
            return Order::query()->create([
                'order_number' => $this->orderNumbers->generate(),
                'checkout_idempotency_key' => $draft->idempotencyKey,
                'idempotency_payload_hash' => $draft->idempotencyPayloadHash,
                'is_test' => $draft->scenario !== null,
                'customer_email' => $draft->customerEmail,
                'customer_name' => $draft->customerName,
                'customer_phone' => $draft->customerPhone?->raw,
                'customer_phone_msisdn' => $draft->customerPhone?->msisdn,
                'player_id' => $draft->playerId,
                'server_id' => $draft->serverId,
                'game_id' => $draft->gameId,
                'package_id' => $draft->packageId,
                'product_key' => $package?->productKey(),
                'product_name' => $package?->name,
                'supplier_id' => $draft->supplierId,
                'supplier_product_ref' => $draft->supplierProductRef,
                'affiliate_id' => $draft->affiliateId,
                'wallet_reseller_id' => $draft->walletResellerId,
                'voucher_id' => $draft->voucherId,
                'promo_code_id' => $draft->promoCodeId,
                'attributed_promo_code_id' => $draft->attributedPromoCodeId,
                'pricing_basis' => $draft->pricing->basis->value,
                'membership_id' => $draft->pricing->membershipId,
                'member_discount_percent' => $draft->pricing->memberDiscountPercent,
                'member_quota_sen' => $draft->pricing->memberQuotaSen,
                'markup_percent' => $draft->pricing->markupPercent,
                'normal_selling_price' => $draft->pricing->normalSellingPriceSen,
                'night_market_card_id' => $draft->pricing->nightMarketCardId,
                'cost_price' => $draft->pricing->costPriceSen,
                'cost_rate' => Order::COST_RATE_LANDED,
                'standard_selling_price' => $draft->pricing->standardSellingPriceSen,
                'affiliate_markup_pct' => $draft->affiliateMarkupPct,
                'wholesale_markup_pct' => $draft->pricing->wholesaleMarkupPct,
                'selling_price' => $draft->pricing->sellingPriceSen,
                'voucher_discount' => $draft->voucherDiscountSen,
                'promo_discount_sen' => $draft->promoDiscountSen,
                'transaction_fee' => $draft->transactionFeeSen,
                'final_amount' => $draft->resolvedFinalAmountSen(),
                'platform_profit' => $draft->pricing->platformProfitSen,
                'affiliate_profit' => $draft->pricing->affiliateProfitSen,
                'payment_status' => $draft->paymentStatus->value,
                'paid_at' => $draft->paidAt,
                'delivery_status' => $draft->deliveryStatus->value,
                'payment_method' => $draft->paymentMethod,
                'payment_gateway' => $draft->paymentGateway,
                'channel_code' => $draft->channelCode,
                'placed_via' => $draft->placedVia->value,
                // ADR-154 decision 12: a foreign order's charge set; a Malaysian order keeps the column defaults.
            ] + ($draft->charge?->columns() ?? []));
        } catch (UniqueConstraintViolationException $e) {
            // Laravel's own driver-aware detection (same subclass
            // VoucherService::redeem() already relies on) — narrower and
            // safer than the SQLSTATE `23000` string check the two
            // callers used inline before this seam, which also matched a
            // NOT NULL violation.
            throw new DuplicateOrderException(
                "Duplicate order for idempotency key {$draft->idempotencyKey}",
                previous: $e,
            );
        }
    }
}
