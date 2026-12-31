<?php

namespace App\Services\Tracking;

use App\Models\AffiliateSeoSettings;
use App\Models\TrackingContext;
use App\Models\TrackingCredential;

/**
 * ADR-151 decision 8: one vendor's server-side API. Three implementations
 * (GA4 Measurement Protocol, Meta Conversions API, TikTok Events API); the
 * dispatcher and the delivery job only ever see this.
 */
interface TrackingVendor
{
    /** `ga4` | `meta` | `tiktok`, the value stored on `tracking_deliveries.vendor`. */
    public function key(): string;

    /** The brand has both the public ID and this vendor's API secret. */
    public function isConfigured(AffiliateSeoSettings $ids, TrackingCredential $credentials): bool;

    /** Ad vendors that match a buyer by hashed email and phone (ADR-151 2026-12-31 addendum); the job gives it to no other. */
    public function takesHashedContact(): bool;

    /**
     * Sends one purchase. Throws on any failure, so the job retries it.
     *
     * @param  string  $siteOrigin  the brand's canonical origin, for the page URL vendors require
     * @param  HashedContact|null  $contact  the buyer's hashed email and phone, null when `HashedContact::ofOrder()` says it may not go
     */
    public function sendPurchase(PurchaseEvent $event, ?TrackingContext $context, AffiliateSeoSettings $ids, TrackingCredential $credentials, string $siteOrigin, ?HashedContact $contact): void;
}
