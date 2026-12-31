<?php

namespace App\Jobs\Tracking;

use App\Models\Affiliate;
use App\Models\AffiliateSeoSettings;
use App\Models\MembershipCheckoutAttempt;
use App\Models\Order;
use App\Models\TrackingContext;
use App\Models\TrackingCredential;
use App\Models\TrackingDelivery;
use App\Services\Tracking\HashedContact;
use App\Services\Tracking\PurchaseEvent;
use App\Services\Tracking\TrackingDispatcher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * ADR-151 decision 13: sends one `tracking_deliveries` row to its vendor, on
 * its own `tracking` queue so a vendor outage never delays an order job.
 * The event is rebuilt from the order or attempt at send time. Five tries
 * with backoff, then `failed` (the daily alert reports it).
 */
final class DeliverTrackingEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public function __construct(public readonly int $deliveryId)
    {
        $this->onQueue('tracking');
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300, 900, 1800];
    }

    public function handle(TrackingDispatcher $dispatcher): void
    {
        $delivery = TrackingDelivery::query()->find($this->deliveryId);
        if ($delivery === null || $delivery->status !== TrackingDelivery::STATUS_PENDING) {
            return;
        }

        $order = $delivery->subject_type === PurchaseEvent::SUBJECT_ORDER ? Order::query()->find($delivery->subject_id) : null;
        $event = match ($delivery->subject_type) {
            PurchaseEvent::SUBJECT_ORDER => $order !== null ? PurchaseEvent::fromOrder($order) : null,
            PurchaseEvent::SUBJECT_MEMBERSHIP => ($attempt = MembershipCheckoutAttempt::query()->find($delivery->subject_id)) ? PurchaseEvent::fromMembershipAttempt($attempt) : null,
            default => null,
        };
        $brand = Affiliate::query()->find($delivery->affiliate_id);
        $ids = AffiliateSeoSettings::query()->where('affiliate_id', $delivery->affiliate_id)->first();
        $credentials = TrackingCredential::query()->where('affiliate_id', $delivery->affiliate_id)->first();
        $vendor = $dispatcher->vendor($delivery->vendor);

        // Gone or switched off since it was queued: terminal, not retryable.
        if ($event === null || $brand === null || $ids === null || $credentials === null || $vendor === null || ! $vendor->isConfigured($ids, $credentials)) {
            $delivery->update(['status' => TrackingDelivery::STATUS_FAILED, 'last_error' => 'Subject, brand or vendor configuration no longer available']);

            return;
        }

        $context = TrackingContext::query()
            ->where('subject_type', $delivery->subject_type)
            ->where('subject_id', $delivery->subject_id)
            ->first();

        // ADR-151 2026-12-31 addendum: orders only (the checkout tick names the Privacy Policy;
        // the membership form has none), read now so switching it off covers what is queued.
        $contact = $order !== null && $vendor->takesHashedContact() ? HashedContact::ofOrder($order, $credentials) : null;

        $delivery->increment('attempts');

        try {
            $vendor->sendPurchase($event, $context, $ids, $credentials, $brand->canonicalOrigin(), $contact);
        } catch (Throwable $e) {
            $delivery->update(['last_error' => mb_substr($e->getMessage(), 0, 1000)]);

            throw $e;
        }

        $delivery->update(['status' => TrackingDelivery::STATUS_SENT, 'sent_at' => now(), 'last_error' => null]);
    }

    public function failed(?Throwable $e): void
    {
        TrackingDelivery::query()
            ->whereKey($this->deliveryId)
            ->where('status', TrackingDelivery::STATUS_PENDING)
            ->update(['status' => TrackingDelivery::STATUS_FAILED]);
    }
}
