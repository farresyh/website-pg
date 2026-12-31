<?php

namespace App\Services\Tracking;

use App\Models\AffiliateSeoSettings;
use App\Models\TrackingContext;
use App\Models\TrackingCredential;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * GA4 Measurement Protocol (ADR-151 decision 8). For an owned brand with an
 * API secret this is the brand's only GA4 purchase: the browser skips its
 * own (decision 9, S2), because Google documents no de-duplication between
 * the two. Without the browser's `client_id` a random one is used, so
 * revenue stays complete and the source reads "(not set)" (decision 12).
 * `session_id` ties the purchase to the session's source.
 */
final class Ga4MeasurementProtocol implements TrackingVendor
{
    public function key(): string
    {
        return 'ga4';
    }

    public function isConfigured(AffiliateSeoSettings $ids, TrackingCredential $credentials): bool
    {
        return filled($ids->ga_measurement_id) && filled($credentials->ga4_api_secret);
    }

    public function takesHashedContact(): bool
    {
        return false;
    }

    public function sendPurchase(PurchaseEvent $event, ?TrackingContext $context, AffiliateSeoSettings $ids, TrackingCredential $credentials, string $siteOrigin, ?HashedContact $contact): void
    {
        $params = [
            'transaction_id' => $event->ref,
            'value' => $event->valueMajor(),
            'currency' => $event->value->currency,
            'items' => [[
                'item_id' => $event->itemId(),
                'item_name' => $event->itemName,
                'item_category' => $event->kind,
                'item_category2' => $event->gameName,
            ]],
            'engagement_time_msec' => 1,
        ];
        if ($event->coupon !== null) {
            $params['coupon'] = $event->coupon;
        }
        if (filled($context?->ga_session_id)) {
            $params['session_id'] = $context->ga_session_id;
        }

        $response = Http::timeout(10)->connectTimeout(5)
            ->withQueryParameters(['measurement_id' => $ids->ga_measurement_id, 'api_secret' => $credentials->ga4_api_secret])
            ->post('https://www.google-analytics.com/mp/collect', [
                'client_id' => $context?->ga_client_id ?: random_int(1_000_000_000, 2_147_483_647).'.'.$event->occurredAt->getTimestamp(),
                'timestamp_micros' => $event->occurredAt->getTimestamp() * 1_000_000,
                'events' => [['name' => 'purchase', 'params' => $params]],
            ]);

        // MP answers 2xx even to a malformed body; a non-2xx is a transport or auth failure.
        if (! $response->successful()) {
            throw new RuntimeException("GA4 Measurement Protocol answered {$response->status()}");
        }
    }
}
