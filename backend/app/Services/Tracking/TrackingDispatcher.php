<?php

namespace App\Services\Tracking;

use App\Jobs\Tracking\DeliverTrackingEvent;
use App\Models\Affiliate;
use App\Models\AffiliateSeoSettings;
use App\Models\TrackingCredential;
use App\Models\TrackingDelivery;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * ADR-151 decisions 8 and 13: queues one server-side purchase per vendor the
 * brand has configured. Owned brands only (an Affiliate's pixels get the
 * browser copy alone). The `(subject, vendor, event)` unique key makes
 * every repeat a no-op: a replayed CHIP webhook, a reconcile sweep, the
 * listener firing again on a delivery-status change.
 */
final class TrackingDispatcher
{
    /** @param  list<TrackingVendor>  $vendors */
    public function __construct(private readonly array $vendors) {}

    public function dispatchPurchase(string $subjectType, int $subjectId, ?Affiliate $brand): void
    {
        if ($brand === null || ! $brand->is_owned) {
            return;
        }

        $credentials = TrackingCredential::query()->where('affiliate_id', $brand->id)->first();
        $ids = AffiliateSeoSettings::query()->where('affiliate_id', $brand->id)->first();
        if ($credentials === null || $ids === null) {
            return;
        }

        foreach ($this->vendors as $vendor) {
            if (! $vendor->isConfigured($ids, $credentials)) {
                continue;
            }

            try {
                $delivery = TrackingDelivery::query()->create([
                    'subject_type' => $subjectType,
                    'subject_id' => $subjectId,
                    'affiliate_id' => $brand->id,
                    'vendor' => $vendor->key(),
                    'event' => 'purchase',
                    'status' => TrackingDelivery::STATUS_PENDING,
                ]);
            } catch (UniqueConstraintViolationException) {
                continue;
            }

            DeliverTrackingEvent::dispatch($delivery->id);
        }
    }

    public function vendor(string $key): ?TrackingVendor
    {
        foreach ($this->vendors as $vendor) {
            if ($vendor->key() === $key) {
                return $vendor;
            }
        }

        return null;
    }

    /** True when the server sends this brand's GA4 purchase, so the browser must not (decision 9). */
    public function ownsGa4Purchase(Affiliate $brand, ?AffiliateSeoSettings $ids): bool
    {
        if (! $brand->is_owned || $ids === null) {
            return false;
        }
        $credentials = TrackingCredential::query()->where('affiliate_id', $brand->id)->first();

        return $credentials !== null && ($this->vendor('ga4')?->isConfigured($ids, $credentials) ?? false);
    }
}
