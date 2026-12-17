<?php

namespace App\Http\Controllers;

use App\Models\Affiliate;
use App\Models\AffiliateBranding;
use App\Models\AffiliateSeoSettings;
use App\Models\CrawlerRule;
use App\Models\Faq;
use App\Models\Redirect;
use App\Models\SeoRegionText;
use App\Services\Cache\NextRevalidation;
use App\Services\Region\Region;
use App\Services\Tracking\TrackingDispatcher;
use App\Support\StorefrontBrand;
use App\Support\StorefrontRegion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;

/**
 * ADR-029: public, guest-callable storefront SEO data — settings/
 * templates/pixel IDs for generateMetadata(), redirects for
 * middleware.ts's in-memory cache (decision 9), crawler rules for
 * app/robots.ts (addendum 2 decision 14). Same no-auth reasoning as
 * BrandingController (ADR-011). Brand resolved per `Host` (ADR-060,
 * `storefront.brand` middleware); the per-cache-key `{affiliate->id}`
 * already isolates brands. Merging the primary's admin-central meta
 * templates with a third-party brand's own pixel IDs (ADR-060 addendum)
 * is PR-6 — PR-2 just resolves the right row.
 *
 * `scripts()` (addendum 2 decision 13's admin-authored <script> feed)
 * removed by ADR-101 decision 9 — it defeated any CSP allowlist by
 * design; the `ga_measurement_id`/`fb_pixel_id`/`tiktok_pixel_id` fields
 * above already cover the only three vendors it was ever used for.
 */
class SeoController extends Controller
{
    private const CACHE_TTL_SECONDS = 60;

    public function __construct(
        private readonly StorefrontBrand $brand,
        private readonly StorefrontRegion $region,
    ) {}

    public function settings(): JsonResponse
    {
        $affiliate = $this->brand->get();
        $region = $this->region->region();

        $payload = Cache::remember(
            self::cacheKey($affiliate->id, $region),
            self::CACHE_TTL_SECONDS,
            function () use ($affiliate, $region) {
                $primary = Affiliate::query()->where('is_primary', true)->first();
                $primarySettings = $primary ? AffiliateSeoSettings::query()->where('affiliate_id', $primary->id)->first() : null;
                $affiliateSettings = ($primary && $affiliate->id === $primary->id)
                    ? $primarySettings
                    : AffiliateSeoSettings::query()->where('affiliate_id', $affiliate->id)->first();

                // ADR-060 addendum: pixel IDs are per-brand; meta templates,
                // default meta, and schema toggles are admin-central on the primary.
                // The OG image is the exception: a picture has no {store_name}
                // token, so the primary's would put PekanGame's brand on a
                // whitelabel share card. Each brand reads its own row
                // (ADR-060 2026-11-03 addendum).
                // ADR-154 PR 7b-3 addendum: the four text fields are the request
                // region's, platform-wide; abroad a blank stays blank, never Malaysia's.
                $text = self::regionText($region, $primarySettings);

                return [
                    'default_meta_title' => $text['default_meta_title'],
                    'default_meta_description' => $text['default_meta_description'],
                    'default_og_image' => $affiliateSettings?->default_og_image,
                    'meta_title_template' => $text['meta_title_template'],
                    'meta_description_template' => $text['meta_description_template'],
                    'ga_measurement_id' => $affiliateSettings?->ga_measurement_id,
                    'fb_pixel_id' => $affiliateSettings?->fb_pixel_id,
                    'tiktok_pixel_id' => $affiliateSettings?->tiktok_pixel_id,
                    // ADR-151 decision 9: the server sends this brand's GA4
                    // purchase, so the storefront must not send its own.
                    // ADR-151 decision 15: our Clarity never loads on an Affiliate's pages, decided here, not in the storefront.
                    'clarity_project_id' => $affiliate->is_owned ? $affiliateSettings?->clarity_project_id : null,
                    'ga4_server_purchase' => app(TrackingDispatcher::class)->ownsGa4Purchase($affiliate, $affiliateSettings),
                    'schema_organization_enabled' => $primarySettings?->schema_organization_enabled ?? true,
                    'schema_product_enabled' => $primarySettings?->schema_product_enabled ?? true,
                    'schema_breadcrumb_enabled' => $primarySettings?->schema_breadcrumb_enabled ?? true,
                ];
            },
        );

        return response()->json($payload);
    }

    /**
     * Consumed by storefront middleware.ts (decision 9) to build its
     * in-memory redirect cache — a cache-miss costs one call here, every
     * other request in the TTL window costs nothing.
     */
    public function redirects(): JsonResponse
    {
        $affiliate = $this->brand->get();

        $payload = Cache::remember(
            "catalog.public.redirects.{$affiliate->id}",
            self::CACHE_TTL_SECONDS,
            fn () => Redirect::query()
                ->where('affiliate_id', $affiliate->id)
                ->get(['id', 'from_path', 'to_path', 'status_code'])
                ->toArray(),
        );

        return response()->json($payload);
    }

    /**
     * Fire-and-forget from middleware.ts on an actual redirect hit
     * (addendum 2 decision 15). Silently no-ops on an unknown path —
     * this only ever fires right after a successful cache-lookup match,
     * a miss here means the DB row was deleted between cache refreshes.
     */
    public function recordRedirectHit(Request $request): JsonResponse
    {
        $affiliate = $this->brand->get();
        $fromPath = (string) $request->input('from_path');

        Redirect::query()
            ->where('affiliate_id', $affiliate->id)
            ->where('from_path', $fromPath)
            ->increment('hit_count');

        return response()->json(null, 204);
    }

    /**
     * Consumed by storefront app/robots.ts (addendum 2 decision 14).
     * `crawler_default_disallow_paths` (2026-08-22 refinement, founder
     * request) is merged into every *allowed* bot's own disallow list
     * here — server-side, not left to the storefront — because a
     * robots.txt `User-agent` block never inherits from `*`; a bot
     * with its own named block ignores whatever `*` disallows
     * entirely. Merging once here means a path added to the shared
     * default covers every bot automatically, including ones added to
     * `crawler_rules` later, with zero per-row duplication.
     */
    /**
     * ADR-140 2026-12-17 addendum (2), decision 8: the IndexNow key file's
     * text, served by the storefront at `/indexnow-key.txt`. The primary
     * brand only, the one whose pages `IndexNow::submit()` names.
     */
    public function indexNowKey(): Response
    {
        $key = config('services.indexnow.key');
        abort_unless($this->brand->get()->is_primary && is_string($key) && $key !== '', 404);

        return response($key, 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    public function robots(): JsonResponse
    {
        // Crawler rules are platform-central (`CrawlerRule` is not
        // brand-scoped) and this cache key is global — kept on the
        // primary, not the resolved brand, so one brand's robots request
        // can't poison another's cached disallow list.
        $affiliate = Affiliate::primary();

        $payload = Cache::remember(
            'catalog.public.crawler_rules',
            self::CACHE_TTL_SECONDS,
            function () use ($affiliate) {
                $settings = AffiliateSeoSettings::query()->where('affiliate_id', $affiliate->id)->first();
                $defaultDisallow = $settings?->crawler_default_disallow_paths ?? [];

                return CrawlerRule::query()
                    ->orderBy('sort_order')
                    ->get(['bot_name', 'user_agent', 'is_allowed', 'crawl_delay', 'disallow_paths'])
                    ->map(function (CrawlerRule $rule) use ($defaultDisallow) {
                        if ($rule->is_allowed) {
                            $rule->disallow_paths = array_values(array_unique([
                                ...($rule->disallow_paths ?? []),
                                ...$defaultDisallow,
                            ]));
                        }

                        return $rule;
                    })
                    ->toArray();
            },
        );

        return response()->json($payload);
    }

    /**
     * ADR-120 decision 13: the platform FAQ for the homepage text and its
     * `FAQPage` JSON-LD, `{store_name}` resolved against the serving brand
     * (same substitution as BrandingController's footer/legal text).
     */
    public function faqs(): JsonResponse
    {
        $affiliate = $this->brand->get();

        $payload = Cache::remember(
            "catalog.public.faqs.{$affiliate->id}",
            self::CACHE_TTL_SECONDS,
            function () use ($affiliate) {
                $storeName = AffiliateBranding::query()->where('affiliate_id', $affiliate->id)->value('store_name')
                    ?? $affiliate->business_name;

                return Faq::query()
                    ->where('is_active', true)
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->get(['question', 'answer'])
                    ->map(fn (Faq $faq) => [
                        'question' => str_replace('{store_name}', $storeName, $faq->question),
                        'answer' => str_replace('{store_name}', $storeName, $faq->answer),
                    ])
                    ->all();
            },
        );

        return response()->json($payload);
    }

    /** The FAQ is one platform set, so a write invalidates every brand's copy. */
    public static function forgetFaqCache(): void
    {
        foreach (Affiliate::query()->pluck('id') as $affiliateId) {
            Cache::forget("catalog.public.faqs.{$affiliateId}");
        }

        NextRevalidation::purge();
    }

    /**
     * The four text fields for `$region`: Malaysia's live on the primary's
     * settings row, a foreign region's on its own `seo_region_texts` row.
     *
     * @return array<string, string|null>
     */
    private static function regionText(Region $region, ?AffiliateSeoSettings $primarySettings): array
    {
        $row = $region === Region::MY
            ? $primarySettings
            : SeoRegionText::query()->where('region', $region->value)->first();

        return array_combine(SeoRegionText::FIELDS, array_map(fn (string $field) => $row?->{$field}, SeoRegionText::FIELDS));
    }

    private static function cacheKey(int $affiliateId, Region $region): string
    {
        return "catalog.public.seo.{$affiliateId}.{$region->value}";
    }

    public static function forgetCache(int $affiliateId): void
    {
        Cache::forget("catalog.public.redirects.{$affiliateId}");

        // The text is platform-wide: a primary or region save reaches every brand, in every region.
        $primary = Affiliate::query()->where('is_primary', true)->first();
        $affiliateIds = $primary && $affiliateId === $primary->id
            ? Affiliate::query()->pluck('id')->all()
            : [$affiliateId];
        foreach ($affiliateIds as $id) {
            foreach (Region::cases() as $region) {
                Cache::forget(self::cacheKey($id, $region));
            }
        }

        NextRevalidation::purge(); // ADR-071 PR2 — robots.txt stays force-dynamic, not in the Next cache
    }

    public static function forgetRobotsCache(): void
    {
        Cache::forget('catalog.public.crawler_rules');
    }
}
