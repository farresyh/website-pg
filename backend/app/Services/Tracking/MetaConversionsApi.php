<?php

namespace App\Services\Tracking;

use App\Models\AffiliateSeoSettings;
use App\Models\TrackingContext;
use App\Models\TrackingCredential;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Meta Conversions API (ADR-151 decision 8). The browser Pixel sends the
 * same Purchase with `eventID` = the order number, and Meta drops the
 * second copy (same event name and ID, 48 hours). Website events require
 * `client_user_agent` and `event_source_url` (S4).
 */
final class MetaConversionsApi implements TrackingVendor
{
    public function key(): string
    {
        return 'meta';
    }

    public function isConfigured(AffiliateSeoSettings $ids, TrackingCredential $credentials): bool
    {
        return filled($ids->fb_pixel_id) && filled($credentials->meta_capi_token);
    }

    public function takesHashedContact(): bool
    {
        return true;
    }

    public function sendPurchase(PurchaseEvent $event, ?TrackingContext $context, AffiliateSeoSettings $ids, TrackingCredential $credentials, string $siteOrigin, ?HashedContact $contact): void
    {
        $userData = array_filter([
            'client_ip_address' => $context?->ip,
            'client_user_agent' => $context?->user_agent,
            'fbp' => $context?->fbp,
            'fbc' => $context?->fbc,
            'em' => $contact?->email,
            'ph' => $contact?->phoneDigits,
        ]);

        $version = config('services.meta_capi.graph_version');
        $response = Http::timeout(10)->connectTimeout(5)
            // The token goes in the body, not the URL, so it never lands in a URL log.
            ->post("https://graph.facebook.com/{$version}/{$ids->fb_pixel_id}/events", [
                'access_token' => (string) $credentials->meta_capi_token,
                'data' => [[
                    'event_name' => 'Purchase',
                    'event_time' => $event->occurredAt->getTimestamp(),
                    'event_id' => $event->ref,
                    'action_source' => 'website',
                    'event_source_url' => $siteOrigin.($context?->page_path ?: '/'),
                    'user_data' => $userData === [] ? (object) [] : $userData,
                    'custom_data' => [
                        'currency' => $event->value->currency,
                        'value' => $event->valueMajor(),
                        'content_ids' => [$event->itemId()],
                        'content_name' => $event->itemName,
                        'content_type' => 'product',
                    ],
                ]],
            ]);

        if (! $response->successful()) {
            throw new RuntimeException("Meta Conversions API answered {$response->status()}: ".mb_substr($response->body(), 0, 300));
        }
    }
}
