<?php

namespace App\Mcp\Tools;

use App\Models\Order;

/** ADR-155: one order as an agent may see it: no secrets, no customer-written text, contact masked. */
final class OrderSummary
{
    public static function of(Order $order): array
    {
        return [
            'order_number' => $order->order_number,
            'is_test' => (bool) $order->is_test,
            'created_at' => $order->created_at?->toIso8601String(),
            'paid_at' => $order->paid_at?->toIso8601String(),
            'delivered_at' => $order->delivered_at?->toIso8601String(),
            'payment_status' => $order->payment_status?->value,
            'delivery_status' => $order->delivery_status?->value,
            'payment_method' => $order->payment_method,
            'placed_via' => $order->placed_via?->value ?? $order->placed_via,
            'region' => $order->region?->value ?? $order->region,
            'game' => $order->game?->name,
            'package' => $order->product_name ?? $order->package?->name,
            'player' => $order->publicPlayerLabel(),
            'supplier' => $order->supplier?->name,
            'pricing_basis' => $order->pricing_basis?->value ?? $order->pricing_basis,
            'affiliate_id' => $order->affiliate_id,
            'wallet_reseller_id' => $order->wallet_reseller_id,
            'customer_email' => $order->customer_email,
            'customer_phone' => $order->customer_phone_msisdn,
            'money_sen' => [
                'cost_price' => $order->cost_price,
                'selling_price' => $order->selling_price,
                'voucher_discount' => $order->voucher_discount,
                'promo_discount' => $order->promo_discount_sen,
                'transaction_fee' => $order->transaction_fee,
                'final_amount' => $order->final_amount,
            ],
        ];
    }
}
