<?php

namespace App\Http\Controllers;

use App\Models\Affiliate;
use App\Models\AffiliateBranding;
use App\Models\AffiliateFooterSettings;
use App\Models\Game;
use App\Models\PlatformSettings;
use App\Services\Cache\NextRevalidation;
use App\Services\Region\Region;
use App\Services\Region\RegionDisplay;
use App\Support\BrandCapabilities;
use App\Support\StorefrontBrand;
use App\Support\StorefrontRegion;
use App\Support\StorefrontThemes;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Mews\Purifier\Facades\Purifier;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * ADR-028 + its 2026-08-22 addendum: public, guest-callable storefront
 * branding/footer/legal content — same no-auth reasoning as
 * CatalogController/HeroSlideController (ADR-011). The brand is resolved
 * per `Host` via `storefront.brand` middleware (ADR-060); `StorefrontBrand`
 * falls back to `Affiliate::primary()` when no `X-Storefront-Host` is set.
 */
class BrandingController extends Controller
{
    private const CACHE_TTL_SECONDS = 60;

    private const LEGAL_PAGES = [
        'terms' => 'terms_content',
        'privacy' => 'privacy_content',
        'about-us' => 'about_us_content',
        'refund-policy' => 'refund_policy_content',
    ];

    public function __construct(
        private readonly StorefrontBrand $brand,
        private readonly StorefrontRegion $region,
    ) {}

    public function show(BrandCapabilities $capabilities): JsonResponse
    {
        $affiliate = $this->brand->get();

        $payload = Cache::remember(
            "catalog.public.branding.{$affiliate->id}",
            self::CACHE_TTL_SECONDS,
            function () use ($affiliate) {
                $branding = AffiliateBranding::query()->where('affiliate_id', $affiliate->id)->first();
                $footer = AffiliateFooterSettings::query()->where('affiliate_id', $affiliate->id)->first();
                $storeName = $branding?->store_name ?? $affiliate->business_name;

                $footerGames = Game::query()
                    ->whereIn('id', $footer?->footer_game_ids ?? [])
                    ->get(['id', 'name', 'slug'])
                    ->keyBy('id');

                // Preserve the admin-picked order — footer_game_ids IS the
                // display order (ADR-028 addendum decision 14), a plain
                // whereIn() would silently reorder by id instead.
                //
                // ->toArray() here is load-bearing, not cosmetic: backend/
                // CLAUDE.md's own documented cache convention (ADR-014's
                // addendum) — Cache::remember() must never store a raw
                // Eloquent Model/Collection, the database driver silently
                // corrupts it into __PHP_Incomplete_Class on the next
                // read. Confirmed live: without this, every cache HIT
                // (i.e. every request except the first one every 60s)
                // returned a truncated footer_games array.
                $orderedFooterGames = collect($footer?->footer_game_ids ?? [])
                    ->map(fn ($id) => $footerGames->get($id))
                    ->filter()
                    ->values()
                    ->toArray();

                return [
                    'store_name' => $storeName,
                    // ADR-120 decision 2. Busted on a domain change by
                    // AffiliateDomainService::propagateChange().
                    'canonical_origin' => $affiliate->canonicalOrigin(),
                    // ADR-140 decision 4: Organization `alternateName` is the
                    // primary brand's only. `is_primary` is DB-enforced unique.
                    'is_primary' => (bool) $affiliate->is_primary,
                    'description' => $branding?->description,
                    // ADR-060 PR-6: derived from `logo_path` via the
                    // gallery disk — a plain string URL or null, safe to
                    // cache (no object-corruption concern).
                    'logo_url' => $branding?->logo_url,
                    'favicon_url' => $branding?->favicon_url,
                    // ADR-150: `theme`, plus the old pair for a storefront that predates it.
                    ...StorefrontThemes::payload($branding?->theme),
                    'support_email' => $branding?->support_email,
                    'support_phone' => $branding?->support_phone,
                    // ADR-116 decision 6: the order status page's WhatsApp
                    // buttons go to the platform's customer-support number
                    // (the one OpenWA reads), for every brand. `support_phone`
                    // above stays the brand's own, for the footer.
                    'order_support_phone' => config('services.openwa.cs_phone'),
                    'telegram_contact_link' => $branding?->telegram_contact_link,
                    'social_links' => $branding?->social_links ?: null,
                    'footer_text' => self::substitute($footer?->footer_text, $storeName),
                    'footer_games' => $orderedFooterGames,
                ];
            },
        );

        // ADR-131 decision 20: per domain, so it stays out of the per-brand cache above (two
        // domains of one brand share that payload but not their approval).
        $payload['payments_enabled'] = $this->brand->paymentsEnabled();

        // ADR-140 2026-11-22 addendum (2): what this brand offers and the two
        // platform-wide facts every storefront states. Read fresh, outside the
        // cache above, so a toggle or a settings save needs no new purge here.
        $platform = PlatformSettings::current();
        $payload['capabilities'] = $capabilities->of($affiliate);
        // ADR-154 2026-12-16 PR 7 addendum, points 4 and 13: the request's region,
        // whether it can be priced now, and every region this brand sells in.
        $payload['region'] = [
            'code' => $this->region->region()->value,
            'currency' => $this->region->currency(),
            'open' => $this->region->isOpen(),
            // PR 7b addendum, points 15–16: MYR amounts the copy uses, converted.
            'display' => RegionDisplay::of($this->region),
        ];
        $payload['regions'] = array_values(array_map(
            fn (Region $region) => $region->value,
            array_filter(Region::cases(), fn (Region $region) => $affiliate->sellsIn($region)),
        ));
        // ADR-140 2026-12-17 addendum (2), decision 2: the one "primary only"
        // gate for the operating company's identity (Organization JSON-LD,
        // llms.txt). Null on every other brand, which never names it.
        $payload['company'] = $affiliate->is_primary && filled($platform->company_legal_name) ? $platform->sellerBlock() : null;
        $payload['delivery_estimate'] = $platform->delivery_estimate;
        $payload['support_hours'] = $platform->support_hours;

        return response()->json($payload);
    }

    /**
     * Decision 11's routes (/terms, /privacy, /about-us, and
     * /refund-policy since 2026-10-22) all
     * resolve through here. Decision 12: sanitized again defensively
     * at this render point, on top of the sanitize-on-save
     * SettingsController already did — belt and braces, not trusting
     * stored data forever just because it was clean once.
     */
    public function legal(string $page): JsonResponse
    {
        if (! array_key_exists($page, self::LEGAL_PAGES)) {
            throw new NotFoundHttpException;
        }

        // ADR-060 addendum: footer + legal content stays admin-only and
        // central — every brand renders the primary's legal text (the
        // `{store_name}` substitution against the resolved brand).
        $resolvedBrand = $this->brand->get();
        $primary = Affiliate::query()->where('is_primary', true)->first() ?? $resolvedBrand;
        $column = self::LEGAL_PAGES[$page];

        $payload = Cache::remember(
            "catalog.public.branding.{$resolvedBrand->id}.legal.{$page}",
            self::CACHE_TTL_SECONDS,
            function () use ($resolvedBrand, $primary, $column) {
                $branding = AffiliateBranding::query()->where('affiliate_id', $resolvedBrand->id)->first();
                $footer = AffiliateFooterSettings::query()->where('affiliate_id', $primary->id)->first();
                $storeName = $branding?->store_name ?? $resolvedBrand->business_name;
                $content = $footer?->{$column};

                return [
                    'content' => $content === null ? null : Purifier::clean(self::substitute($content, $storeName), 'rich_text'),
                ];
            },
        );

        return response()->json($payload);
    }

    /**
     * Decision 13: only the exact literal `{store_name}` token is
     * replaced — any other brace sequence (a typo, an unrecognized
     * token) is left verbatim, no error.
     */
    private static function substitute(?string $content, string $storeName): ?string
    {
        return $content === null ? null : str_replace('{store_name}', $storeName, $content);
    }

    public static function forgetCache(int $affiliateId): void
    {
        Cache::forget("catalog.public.branding.{$affiliateId}");
        foreach (array_keys(self::LEGAL_PAGES) as $page) {
            Cache::forget("catalog.public.branding.{$affiliateId}.legal.{$page}");
        }

        $primary = Affiliate::query()->where('is_primary', true)->first();
        if ($primary && $affiliateId === $primary->id) {
            $otherAffiliates = Affiliate::query()->where('id', '!=', $primary->id)->pluck('id');
            foreach ($otherAffiliates as $otherId) {
                foreach (array_keys(self::LEGAL_PAGES) as $page) {
                    Cache::forget("catalog.public.branding.{$otherId}.legal.{$page}");
                }
            }
        }

        NextRevalidation::purge(); // ADR-071 PR2
    }
}
