<?php

namespace App\Services\Payment;

use App\Models\Order;
use App\Models\PaymentHandoff;
use App\Models\PaymentMethod;
use App\Services\Order\PaymentStatus;
use App\Support\Money;
use Carbon\CarbonInterface;

/**
 * Our own QR for a Pending order, for any gateway that hands one back
 * (`PaymentHandoff::KIND_QR`), read by the status payload, the checkout
 * response and the QR image (ADR-022 2026-12-14 second addendum, decision 7).
 *
 * The QR lives `qr_lifetime_seconds` from its hand-off (the method row), or
 * the order's payment window when the row sets none. Once it has ended,
 * `payload` is null while the order is still Pending, so the page says "QR
 * expired" until the gateway settles the order (decision 8). Anyone with the
 * order number sees it: it pays only this order, to us, for a fixed amount.
 */
final class PaymentQr
{
    /** @return array{payload: ?string, method: ?string, amount: array{minor: int, currency: string, display: string}, expires_at: string}|null */
    public static function forOrder(Order $order): ?array
    {
        $handoff = self::handoff($order);
        $expiresAt = $handoff === null ? null : self::expiresAt($order, $handoff);

        if ($expiresAt === null) {
            return null;
        }

        return [
            'payload' => $expiresAt->isFuture() ? $handoff->target : null,
            'method' => PaymentMethod::customerLabel($order->channel_code, $order->payment_method),
            'amount' => Money::json($order->expectedCharge()),
            'expires_at' => $expiresAt->toISOString(),
        ];
    }

    /** The QR's text while it can still be paid, else null (the image endpoint). */
    public static function livePayload(Order $order): ?string
    {
        return self::forOrder($order)['payload'] ?? null;
    }

    private static function handoff(Order $order): ?PaymentHandoff
    {
        if ($order->payment_status !== PaymentStatus::Pending || $order->payment_gateway === null || $order->payment_ref === null) {
            return null;
        }

        $handoff = PaymentHandoff::for($order->payment_gateway, $order->payment_ref);

        return $handoff?->kind === PaymentHandoff::KIND_QR ? $handoff : null;
    }

    private static function expiresAt(Order $order, PaymentHandoff $handoff): ?CarbonInterface
    {
        $seconds = $order->channel_code === null ? null
            : PaymentMethod::query()->forChannel($order->channel_code)->value('qr_lifetime_seconds');

        return $seconds !== null ? ($handoff->created_at ?? $order->created_at)->copy()->addSeconds((int) $seconds) : $order->payment_expires_at;
    }
}
