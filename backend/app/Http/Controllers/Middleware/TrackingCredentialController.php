<?php

namespace App\Http\Controllers\Middleware;

use App\Http\Controllers\Controller;
use App\Http\Controllers\SeoController;
use App\Http\Requests\Middleware\UpdateTrackingCredentialRequest;
use App\Models\Affiliate;
use App\Models\AffiliateSeoSettings;
use App\Models\TrackingCredential;
use App\Models\TrackingDelivery;
use Illuminate\Http\JsonResponse;

/**
 * ADR-151 decision 14: /middleware → Tracking. Each owned brand's
 * server-side tracking secrets (GA4 Measurement Protocol API secret, Meta
 * Conversions API token, TikTok Events API token), plus the brand's Clarity
 * project ID (not a secret; owned brands only, decision 15). A secret is never
 * returned: only whether it is set and its last four characters. Writes
 * are super_admin and behind `mfa.stepup` (routes/api/admin/middleware.php).
 */
class TrackingCredentialController extends Controller
{
    private const SECRETS = ['ga4_api_secret', 'meta_capi_token', 'tiktok_events_token'];

    public function index(): JsonResponse
    {
        $brands = Affiliate::query()->where('is_owned', true)->orderByDesc('is_primary')->orderBy('id')->get();

        return response()->json($brands->map(fn (Affiliate $brand) => $this->present($brand))->values());
    }

    public function update(UpdateTrackingCredentialRequest $request, int $affiliate): JsonResponse
    {
        $brand = Affiliate::query()->findOrFail($affiliate);
        if (! $brand->is_owned) {
            // Decision 8: an Affiliate's purchases are browser-only; we hold no token of theirs.
            return response()->json(['message' => 'Server-side tracking is for owned brands only.'], 422);
        }

        $credentials = TrackingCredential::query()->firstOrNew(['affiliate_id' => $brand->id]);
        foreach (self::SECRETS as $key) {
            if ($request->has($key)) {
                $credentials->{$key} = filled($request->validated($key)) ? $request->validated($key) : null;
            }
        }
        if ($request->has('send_hashed_contact')) {
            // On again starts from now; saving it on while it is on keeps the first time.
            $credentials->hashed_contact_from = $request->boolean('send_hashed_contact') ? ($credentials->hashed_contact_from ?? now()) : null;
        }
        $credentials->save();

        if ($request->has('clarity_project_id')) {
            AffiliateSeoSettings::query()->updateOrCreate(['affiliate_id' => $brand->id], ['clarity_project_id' => $request->validated('clarity_project_id') ?: null]);
        }

        // The storefront's `ga4_server_purchase` flag and Clarity ID read these.
        SeoController::forgetCache($brand->id);

        return response()->json($this->present($brand));
    }

    /** @return array<string, mixed> */
    private function present(Affiliate $brand): array
    {
        $credentials = TrackingCredential::query()->where('affiliate_id', $brand->id)->first();
        $ids = AffiliateSeoSettings::query()->where('affiliate_id', $brand->id)->first();

        $secrets = [];
        foreach (self::SECRETS as $key) {
            $value = (string) ($credentials?->{$key} ?? '');
            $secrets[$key] = ['set' => $value !== '', 'last4' => $value !== '' ? mb_substr($value, -4) : null];
        }

        $since = now()->subDay();

        return [
            'affiliate_id' => $brand->id,
            'brand_name' => $brand->business_name,
            'pixel_ids' => [
                'ga4' => filled($ids?->ga_measurement_id),
                'meta' => filled($ids?->fb_pixel_id),
                'tiktok' => filled($ids?->tiktok_pixel_id),
            ],
            'clarity_project_id' => $ids?->clarity_project_id,
            'secrets' => $secrets,
            'send_hashed_contact' => $credentials?->hashed_contact_from !== null,
            'last_24h' => [
                'sent' => TrackingDelivery::query()->where('affiliate_id', $brand->id)->where('status', TrackingDelivery::STATUS_SENT)->where('updated_at', '>=', $since)->count(),
                'failed' => TrackingDelivery::query()->where('affiliate_id', $brand->id)->where('status', TrackingDelivery::STATUS_FAILED)->where('updated_at', '>=', $since)->count(),
            ],
            'updated_at' => $credentials?->updated_at?->toISOString(),
        ];
    }
}
