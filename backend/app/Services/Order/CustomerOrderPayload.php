<?php

namespace App\Services\Order;

use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\PlatformSettings;
use App\Services\Membership\BuyerPromo;
use App\Services\Payment\PaymentQr;
use App\Support\ContactMask;
use App\Support\Money;

/**
 * The one customer-safe shape of an order: the Track Order lookup, its
 * `checkPayment`, the `OrderStatusUpdated` broadcast and the reseller bot's
 * status reply all read it (ADR-047, ADR-065). The storefront's
 * `TrackedOrderSchema` is its contract.
 *
 * Never `cost_price`/`standard_selling_price`/profit (internal money) or
 * `supplier_response`/`payment_ref`/`supplier_ref` (internal operations).
 * The buyer's contact is masked (`ContactMask`). The broadcast carries it
 * whole, so it stays small: the QR is its text only, never an image
 * (Reverb's 10,000-byte message limit; ADR-047 2026-12-14 addendum).
 */
final class CustomerOrderPayload
{
    /** @return array<string, mixed> */
    public static function for(Order $order): array
    {
        return [
            'order_number' => $order->order_number,
            'game' => $order->game !== null ? ['name' => $order->game->name, 'slug' => $order->game->slug] : null,
            // ADR-022 2026-12-14 second addendum, decision 10: Try Again picks the package again.
            'package_id' => $order->package_id,
            'package_name' => $order->publicProductName(),
            // ADR-125 decisions 31/38: a login order's identifier is half
            // its login, so it is masked; a UID order is unchanged.
            'player_id' => $order->isLoginOrder() ? $order->publicPlayerLabel() : $order->player_id,
            'server_id' => $order->isLoginOrder() ? null : $order->server_id,
            'fulfilment_kind' => $order->isLoginOrder() ? 'login' : 'uid',
            // The label the customer typed it under, e.g. "Roblox email".
            'player_label' => $order->isLoginOrder() ? ($order->game?->identifierField()['label'] ?? 'Login') : null,
            // ADR-124 decision 9: the login is wiped about this many hours
            // after the order closes.
            'login_wipe_hours' => $order->isLoginOrder() ? PlatformSettings::current()->credential_close_grace_hours : null,
            // ADR-065: masked contact — recognition aid for the buyer,
            // nothing usable for a stranger with the order number.
            'customer_name_masked' => ContactMask::name($order->customer_name),
            'customer_email_masked' => ContactMask::email($order->customer_email),
            'customer_phone_masked' => ContactMask::phone($order->customer_phone),
            // ADR-065: customer-facing payment breakdown — the charged
            // price (never `standard_selling_price`), the fee and the
            // voucher deduction the buyer already saw at checkout.
            'payment_method' => $order->payment_method,
            // ADR-022 2026-12-11 PayLater addendum, decision 10: the method's name, as the receipt says it.
            'payment_method_label' => PaymentMethod::customerLabel($order->channel_code, $order->payment_method),
            'selling_price' => $order->selling_price,
            'voucher_discount' => $order->voucher_discount ?? 0,
            // ADR-118 V18: the KOL promo, already taken off `selling_price`.
            'promo_discount' => (int) $order->promo_discount_sen,
            'transaction_fee' => $order->transaction_fee,
            'final_amount' => $order->final_amount,
            // ADR-154 2026-12-14 4c addendum, decision 2: each amount as the customer
            // paid it, beside the MYR `*_sen`-style keys above until item 226 drops them.
            ...self::money($order),
            // ADR-022 2026-12-14 second addendum, decisions 6–8: the page watches the
            // order until its payment window ends; our own QR while it can be paid.
            'payment_expires_at' => $order->payment_expires_at?->toISOString(),
            'payment_qr' => PaymentQr::forOrder($order),
            'payment_status' => $order->payment_status->value,
            'delivery_status' => $order->delivery_status->value,
            // ADR-147 decision 14: set while a paid order waits for its
            // supplier's cutoff to end (UTC); the storefront formats it.
            'held_until' => $order->heldUntil()?->toISOString(),
            'created_at' => $order->created_at?->toISOString(),
            // ADR-053 decisions 3/4 — drives the storefront's review
            // popup: shown once delivery_status=delivered and this is
            // still false, never re-shown once a review exists.
            'has_review' => $order->review !== null,
            // ADR-126 decision 10: a joki order's climb and latest rank.
            // Labels only — never the payout, share or penjoki.
            'joki' => $order->isJoki() && $order->jokiOrder !== null ? [
                'from' => $order->jokiOrder->from_rank['label'] ?? null,
                'to' => $order->jokiOrder->to_rank['label'] ?? null,
                'current' => $order->jokiOrder->current_rank['label'] ?? null,
                'current_at' => $order->jokiOrder->current_rank_at?->toISOString(),
                'is_express' => $order->jokiOrder->is_express,
            ] : null,
            // ADR-055 2026-12-08 addendum: in this shared shape, not only in
            // show(), because the live update replaces the whole order and
            // would drop the card at the moment it is delivered. Savings only.
            'buyer_promo' => app(BuyerPromo::class)->forOrder($order),
        ];
    }

    /** @return array<string, array{minor: int, currency: string, display: string}> */
    private static function money(Order $order): array
    {
        $money = $order->chargeMoney();

        return [
            'selling_price_money' => Money::json($money['selling']),
            'voucher_discount_money' => Money::json($money['voucher']),
            'promo_discount_money' => Money::json($money['promo']),
            'transaction_fee_money' => Money::json($money['fee']),
            'final_amount_money' => Money::json($money['final']),
        ];
    }
}
