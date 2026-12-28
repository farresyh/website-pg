<?php

namespace App\Services\Reseller\Webhook;

use App\Http\Resources\ResellerApi\OrderResource;
use App\Jobs\Reseller\DeliverResellerWebhook;
use App\Models\Order;
use App\Models\ResellerWebhookDelivery;
use App\Services\Order\PlacedVia;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * ADR-084 PR-3 decision 4: the single entry point that turns "this order
 * reached a terminal state" into a queued webhook delivery — called from
 * `DispatchResellerOrderWebhook` (the `OrderStatusUpdated` listener, for
 * `order.delivered` / `order.failed`) and from
 * `OrderSettlementService::settle()` (for `order.refunded`, which has no
 * `delivery_status` change to listen on; reached from the admin refund
 * action and from ADR-139's automatic Failed-order sweep).
 *
 * Idempotent: the `(order_id, event)` unique index on
 * `reseller_webhook_deliveries` is the structural guarantee — a repeat
 * call for the same (order, event) is a no-op, never a second delivery.
 * Nothing here makes an external call; the actual POST is
 * `DeliverResellerWebhook`'s job.
 */
final class ResellerWebhookDispatcher
{
    public function dispatch(Order $order, ResellerWebhookEvent $event): void
    {
        $isTest = (bool) $order->is_test; // unset on an order that was only just created

        // A test order we placed for ourselves is not the reseller's news (ADR-160); one its own test key placed is (ADR-161).
        if ($order->wallet_reseller_id === null || ($isTest && $order->placed_via !== PlacedVia::ResellerApi)) {
            return;
        }

        $webhook = $order->walletReseller?->webhookFor($isTest);

        if ($webhook === null || ! $webhook->is_active) {
            return;
        }

        // A row already existing for this (order, event) means the
        // delivery was already queued — the terminal state was reached
        // before, or a concurrent listener fire beat us here.
        if (ResellerWebhookDelivery::query()
            ->where('order_id', $order->id)
            ->where('event', $event->value)
            ->exists()
        ) {
            return;
        }

        $payload = [
            ...(new OrderResource($order))->resolve(),
            'event' => $event->value,
            'event_id' => (string) Str::uuid(),
            'occurred_at' => now()->toIso8601String(),
        ];

        try {
            $delivery = ResellerWebhookDelivery::query()->create([
                'reseller_id' => $order->wallet_reseller_id,
                'order_id' => $order->id,
                'event' => $event->value,
                'event_id' => $payload['event_id'],
                'payload' => $payload,
                'status' => ResellerWebhookDelivery::STATUS_PENDING,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Lost the race against a concurrent dispatch for the same
            // (order, event) — the winner queued the job.
            return;
        }

        Log::withContext(['order_number' => $order->order_number]);
        Log::info('Reseller delivery webhook queued', [
            'event' => $event->value,
            'event_id' => $payload['event_id'],
            'reseller_id' => $order->wallet_reseller_id,
        ]);

        DeliverResellerWebhook::dispatch($delivery->id, $isTest);
    }
}
