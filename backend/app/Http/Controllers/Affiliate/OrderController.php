<?php

namespace App\Http\Controllers\Affiliate;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\EarnedProfit;
use App\Services\Order\PaymentStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * ADR-059 decision 2: the affiliate's own storefront orders — list +
 * detail, read-only. `Order` carries `BelongsToAffiliate` (ADR-057), so
 * `affiliate.context` already constrains every query here to this tenant;
 * there is no `where('affiliate_id', …)` to write and no way to widen it
 * from a request parameter.
 *
 * The response shape is deliberately narrow (mirrors TrackOrderController
 * / `backend/AGENTS.md`'s public-response rule): the affiliate sees their
 * own margin (`affiliate_profit` — what they were actually credited, null
 * when nothing was, ADR-108 2026-10-04 addendum — and
 * `affiliate_markup_pct`) but never
 * `cost_price` / `standard_selling_price` / `platform_profit` or any
 * supplier / payment-gateway internal field.
 */
class OrderController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'payment_status' => ['nullable', 'string', 'in:'.implode(',', array_column(PaymentStatus::cases(), 'value'))],
            'delivery_status' => ['nullable', 'string', 'in:'.implode(',', array_column(DeliveryStatus::cases(), 'value'))],
            'search' => ['nullable', 'string', 'max:255'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $orders = Order::query()->real()
            ->with(['game:id,name,slug', 'package:id,name'])
            ->withExists([
                'voucher as has_compensation_voucher',
                'voucherRedemption as has_voucher_restored' => fn ($query) => $query->where('status', 'restored'),
            ])
            ->when($validated['payment_status'] ?? null, fn ($q, $v) => $q->where('payment_status', $v))
            ->when($validated['delivery_status'] ?? null, fn ($q, $v) => $q->deliveryTab($v))
            ->when($validated['search'] ?? null, fn ($q, $v) => $q->where(function ($q) use ($v) {
                $q->where('order_number', 'like', "%{$v}%")
                    ->orWhere('reference_number', 'like', "%{$v}%")
                    ->orWhere('customer_email', 'like', "%{$v}%");
            }))
            ->orderByDesc('created_at')
            ->paginate($validated['per_page'] ?? 20);

        $earned = EarnedProfit::forOrders($orders->getCollection());

        return response()->json($orders->through(fn (Order $order): array => $this->shape($order, $earned[$order->id])));
    }

    public function show(Request $request, string $orderNumber): JsonResponse
    {
        $order = Order::query()->real()
            ->with(['game:id,name,slug', 'package:id,name'])
            ->withExists([
                'voucher as has_compensation_voucher',
                'voucherRedemption as has_voucher_restored' => fn ($query) => $query->where('status', 'restored'),
            ])
            ->where('order_number', $orderNumber)
            ->first();

        if ($order === null) {
            throw new NotFoundHttpException('No order found with that order number.');
        }

        return response()->json($this->shape($order, EarnedProfit::of($order), detail: true));
    }

    /**
     * @param  array{platform: int, affiliate: int}|null  $earned
     * @return array<string, mixed>
     */
    private function shape(Order $order, ?array $earned, bool $detail = false): array
    {
        $base = [
            'order_number' => $order->order_number,
            'reference_number' => $order->reference_number,
            'game' => $order->game !== null ? ['name' => $order->game->name, 'slug' => $order->game->slug] : null,
            'package_name' => $order->package?->name,
            'final_amount' => $order->final_amount,
            // Item 229: what the customer paid, in their currency, when it was not RM (an owned brand abroad).
            'charge' => $order->chargeDisplay(),
            'affiliate_profit' => $earned['affiliate'] ?? null,
            'payment_status' => $order->payment_status->value,
            'delivery_status' => $order->delivery_status->value,
            // ADR-147 decision 14: when a held order will be sent (UTC).
            'held_until' => $order->heldUntil()?->toIso8601ZuluString(),
            'has_compensation_voucher' => (bool) $order->has_compensation_voucher,
            'has_voucher_restored' => (bool) $order->has_voucher_restored,
            'paid_at' => $order->paid_at?->toIso8601String(),
            'created_at' => $order->created_at?->toIso8601String(),
        ];

        if (! $detail) {
            return $base;
        }

        return $base + [
            'customer_email' => $order->customer_email,
            'customer_name' => $order->customer_name,
            'customer_phone' => $order->customer_phone,
            // ADR-125 decision 39: an affiliate sees a login masked.
            'player_id' => $order->isLoginOrder() ? $order->publicPlayerLabel() : $order->player_id,
            'server_id' => $order->isLoginOrder() ? null : $order->server_id,
            'affiliate_markup_pct' => (float) $order->affiliate_markup_pct,
            'voucher_discount' => $order->voucher_discount,
            'promo_discount' => (int) $order->promo_discount_sen,
            'transaction_fee' => $order->transaction_fee,
            'payment_method' => $order->payment_method,
            'delivered_at' => $order->delivered_at?->toIso8601String(),
        ];
    }
}
