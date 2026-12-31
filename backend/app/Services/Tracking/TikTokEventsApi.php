<?php

namespace App\Services\Tracking;

use App\Models\AffiliateSeoSettings;
use App\Models\TrackingContext;
use App\Models\TrackingCredential;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * TikTok Events API v1.3 (ADR-151 decision 8). The browser pixel sends the
 * same event with `event_id` = the order number; TikTok merges copies
 * within 5 minutes and drops later ones within 48 hours. The event name
 * must match the storefront's (`TIKTOK_PURCHASE_EVENT`), confirmed in
 * TikTok Test Events before release.
 */
final class TikTokEventsApi implements TrackingVendor
{
    public const PURCHASE_EVENT = 'CompletePayment';

    public function key(): string
    {
        return 'tiktok';
    }

    public function isConfigured(AffiliateSeoSettings $ids, TrackingCredential $credentials): bool
    {
        return filled($ids->tiktok_pixel_id) && filled($credentials->tiktok_events_token);
    }

    public function takesHashedContact(): bool
    {
        return true;
    }

    public function sendPurchase(PurchaseEvent $event, ?TrackingContext $context, AffiliateSeoSettings $ids, TrackingCredential $credentials, string $siteOrigin, ?HashedContact $contact): void
    {
        $user = array_filter([
            'ip' => $context?->ip,
            'user_agent' => $context?->user_agent,
            'ttp' => $context?->ttp,
            'ttclid' => $context?->ttclid,
            'email' => $contact?->email,
            'phone' => $contact?->phoneE164,
        ]);

        $response = Http::timeout(10)->connectTimeout(5)
            ->withHeaders(['Access-Token' => (string) $credentials->tiktok_events_token])
            ->post('https://business-api.tiktok.com/open_api/v1.3/event/track/', [
                'event_source' => 'web',
                'event_source_id' => $ids->tiktok_pixel_id,
                'data' => [[
                    'event' => self::PURCHASE_EVENT,
                    'event_time' => $event->occurredAt->getTimestamp(),
                    'event_id' => $event->ref,
                    'user' => $user === [] ? (object) [] : $user,
                    'page' => ['url' => $siteOrigin.($context?->page_path ?: '/')],
                    'properties' => [
                        'currency' => $event->value->currency,
                        'value' => $event->valueMajor(),
                        'content_type' => 'product',
                        'contents' => [['content_id' => $event->itemId(), 'content_name' => $event->itemName]],
                    ],
                ]],
            ]);

        // TikTok answers 200 with a non-zero `code` on a rejected event.
        if (! $response->successful() || (int) $response->json('code', -1) !== 0) {
            throw new RuntimeException("TikTok Events API answered {$response->status()}: ".mb_substr($response->body(), 0, 300));
        }
    }
}
