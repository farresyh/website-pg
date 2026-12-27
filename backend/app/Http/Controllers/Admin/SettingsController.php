<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\BrandingController;
use App\Http\Controllers\Controller;
use App\Http\Controllers\GameController;
use App\Http\Requests\Affiliate\Storefront\UploadFaviconRequest;
use App\Http\Requests\Affiliate\Storefront\UploadImageRequest;
use App\Http\Requests\Settings\BulkMarkupRequest;
use App\Http\Requests\Settings\UpdateBrandingRequest;
use App\Http\Requests\Settings\UpdateCustomerLoginPolicyRequest;
use App\Http\Requests\Settings\UpdateFooterSettingsRequest;
use App\Http\Requests\Settings\UpdateNightMarketPolicyRequest;
use App\Http\Requests\Settings\UpdateOpsAlertEmailsRequest;
use App\Http\Requests\Settings\UpdatePlatformSettingsRequest;
use App\Http\Requests\Settings\UpdatePurchaseBalancePolicyRequest;
use App\Http\Requests\Settings\UpdateResellerDormancyPolicyRequest;
use App\Models\Affiliate;
use App\Models\AffiliateBranding;
use App\Models\AffiliateFooterSettings;
use App\Models\OrderCredential;
use App\Models\Package;
use App\Models\PaymentMethod;
use App\Models\PlatformSettings;
use App\Models\PriceChangeLog;
use App\Services\Cache\NextRevalidation;
use App\Services\Media\ImageIngestService;
use App\Services\Pricing\ComboPricingService;
use App\Services\Pricing\PackageMarkupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Mews\Purifier\Facades\Purifier;

/**
 * ADR-028 + its 2026-08-22 addendum: the admin-facing side of the
 * Settings screen's three tabs (Store Branding, Footer Settings,
 * Platform Settings). No maker-checker (decision 15) — plain
 * single-admin save, same tier as every field this controller writes.
 */
class SettingsController extends Controller
{
    /** ADR-089: mirrors the affiliate portal's own constants — see `Affiliate\Storefront\BrandingController`. */
    private const LOGO_MAX_EDGE = 512;

    private const FAVICON_MAX_EDGE = 512;

    public function __construct(
        private readonly PackageMarkupService $markup,
        private readonly ComboPricingService $comboPricing,
        private readonly ImageIngestService $images,
    ) {}

    public function index(): JsonResponse
    {
        $affiliate = Affiliate::primary();

        return response()->json([
            'branding' => $this->brandingFor($affiliate),
            'footer' => $this->footerFor($affiliate),
            'platform' => PlatformSettings::current(),
            // ADR-076 2026-11-12 addendum: the choices for `.topupbaki`'s method, switched-off ones included (flagged).
            'payment_methods' => PaymentMethod::query()->orderBy('category')->orderBy('label')->get(['id', 'label', 'channel_code', 'is_active', 'offered_reseller_topup']),
        ]);
    }

    public function updateBranding(UpdateBrandingRequest $request): JsonResponse
    {
        $affiliate = Affiliate::primary();
        $branding = $this->brandingFor($affiliate);
        $branding->update($request->validated());
        BrandingController::forgetCache($affiliate->id);

        return response()->json($branding);
    }

    /** ADR-089: primary brand's logo — same pipeline as the affiliate portal's `uploadLogo`. */
    public function uploadLogo(UploadImageRequest $request): JsonResponse
    {
        $affiliate = Affiliate::primary();
        $path = $this->images->ingest($request->file('image'), "affiliate-logos/{$affiliate->id}.webp", self::LOGO_MAX_EDGE);

        $branding = $this->brandingFor($affiliate);
        $branding->replaceImage('logo_path', $path);
        BrandingController::forgetCache($affiliate->id);

        return response()->json($branding);
    }

    public function destroyLogo(): JsonResponse
    {
        $affiliate = Affiliate::primary();
        $branding = $this->brandingFor($affiliate);

        if ($branding->logo_path !== null) {
            $this->images->delete($branding->logo_path);
            $branding->logo_path = null;
            $branding->save();
            BrandingController::forgetCache($affiliate->id);
        }

        return response()->json($branding);
    }

    /** ADR-089: primary brand's favicon — separate square asset, see `UploadFaviconRequest`. */
    public function uploadFavicon(UploadFaviconRequest $request): JsonResponse
    {
        $affiliate = Affiliate::primary();
        $path = $this->images->ingest($request->file('image'), "affiliate-favicons/{$affiliate->id}.webp", self::FAVICON_MAX_EDGE);

        $branding = $this->brandingFor($affiliate);
        $branding->replaceImage('favicon_path', $path);
        BrandingController::forgetCache($affiliate->id);

        return response()->json($branding);
    }

    public function destroyFavicon(): JsonResponse
    {
        $affiliate = Affiliate::primary();
        $branding = $this->brandingFor($affiliate);

        if ($branding->favicon_path !== null) {
            $this->images->delete($branding->favicon_path);
            $branding->favicon_path = null;
            $branding->save();
            BrandingController::forgetCache($affiliate->id);
        }

        return response()->json($branding);
    }

    /**
     * Decision 12: The legal-page contents and
     * `footer_text` are sanitized here (the `rich_text` Purifier
     * profile) before being stored — the FormRequest validates shape
     * only, it doesn't transform. Stored value keeps any `{store_name}`
     * token raw (decision 13) — substitution happens only where this
     * content is served to the storefront (Public\BrandingController).
     */
    public function updateFooter(UpdateFooterSettingsRequest $request): JsonResponse
    {
        $affiliate = Affiliate::primary();
        $footer = $this->footerFor($affiliate);

        $data = $request->validated();
        foreach (['footer_text', 'terms_content', 'privacy_content', 'about_us_content', 'refund_policy_content'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null) {
                $data[$field] = Purifier::clean($data[$field], 'rich_text');
            }
        }

        $footer->update($data);
        BrandingController::forgetCache($affiliate->id);

        return response()->json($footer);
    }

    public function updatePlatform(UpdatePlatformSettingsRequest $request): JsonResponse
    {
        $settings = PlatformSettings::current();
        $settings->update($request->validated());

        // ADR-140 2026-11-22 addendum (2) and ADR-141 decision 34: every storefront
        // shows these; the backend reads them fresh, so only the storefront's Data
        // Cache holds them. The company fields are the primary's Organization
        // JSON-LD and llms.txt (2026-12-17 addendum (2), decision 2).
        if ($settings->wasChanged(['delivery_estimate', 'support_hours', 'recent_purchases_ticker_enabled', 'company_legal_name', 'company_reg_no', 'company_address'])) {
            NextRevalidation::purge();
        }

        return response()->json($settings);
    }

    /**
     * ADR-141 decisions 13 and 18, behind step-up: the kill switch and the
     * numbers every card price is computed from. A change reaches checkout at
     * once (each order reads them fresh); the storefront's cached pages may
     * show the switch for up to their cache window, so a change purges them.
     */
    public function updateNightMarketPolicy(UpdateNightMarketPolicyRequest $request): JsonResponse
    {
        $settings = PlatformSettings::current();
        $settings->update($request->validated());

        if ($settings->wasChanged()) {
            NextRevalidation::purge();
        }

        return response()->json($settings);
    }

    /** ADR-131 decision 4 — the per-top-up maximum and the default balance cap, behind step-up. */
    public function updatePurchaseBalancePolicy(UpdatePurchaseBalancePolicyRequest $request): JsonResponse
    {
        $settings = PlatformSettings::current();
        $settings->update($request->validated());

        return response()->json($settings);
    }

    /**
     * ADR-142 decision 25, behind step-up. Turning the switch on stores the
     * moment, which starts every reseller's idle spell (decision 7), so no one
     * is deactivated for days before it was on; turning it off clears it.
     */
    public function updateResellerDormancyPolicy(UpdateResellerDormancyPolicyRequest $request): JsonResponse
    {
        $settings = PlatformSettings::current();
        $data = $request->validated();
        $on = (bool) $data['reseller_dormancy_enabled'];

        $settings->update($data + [
            'reseller_dormancy_enabled_at' => match (true) {
                ! $on => null,
                $settings->reseller_dormancy_enabled => $settings->reseller_dormancy_enabled_at,
                default => now(),
            },
        ]);

        Log::info('Reseller dormancy policy changed', ['enabled' => $on, 'days' => $data['reseller_dormancy_days'], 'admin_user_id' => $request->user()->id]);

        return response()->json($settings);
    }

    /** ADR-159 decision 17: open or close ordering in the reseller portal for every reseller, behind step-up. */
    public function updatePortalOrdering(Request $request): JsonResponse
    {
        $settings = PlatformSettings::current();
        $settings->update($request->validate(['portal_ordering_open' => ['required', 'boolean']]));

        Log::info('Portal ordering switched', ['open' => $settings->portal_ordering_open, 'admin_user_id' => $request->user()->id]);

        return response()->json($settings);
    }

    /** ADR-124 decision 10 — G, H, D, the reveal limit and the consent text, behind step-up. */
    public function updateCustomerLoginPolicy(UpdateCustomerLoginPolicyRequest $request): JsonResponse
    {
        $settings = PlatformSettings::current();
        $settings->update($request->validated());
        if ($settings->wasChanged('credential_max_days')) {
            OrderCredential::refreshExpiry();
        }

        return response()->json($settings);
    }

    /**
     * ADR-039 2026-12-20 addendum: Settings → Platform "Alert emails", behind
     * MFA step-up, since this list decides who hears every ops and security
     * alert. Empty stores null: every active admin.
     */
    public function updateOpsAlertEmails(UpdateOpsAlertEmailsRequest $request): JsonResponse
    {
        $emails = $request->validated('ops_alert_emails');
        $settings = PlatformSettings::current();
        $settings->update(['ops_alert_emails' => $emails === [] ? null : $emails]);

        return response()->json($settings);
    }

    /**
     * SET-2's bulk markup action (decision 4's mechanics, settled at
     * build time; widened 2026-10-02 — ADR-028's addendum, cross-ref
     * ADR-094): a one-time bulk-update over every Package, active or
     * not, so an inactive package's markup never goes stale until it's
     * reactivated — not a stored default for new packages, that's a
     * separate, unbuilt concern. One `PriceChangeLog` row per package
     * actually changed (this is the only markup-editing endpoint that
     * does — `PackageController::updateMarkup()` does not).
     *
     * Non-combo packages are updated first, combos second: a combo's
     * default "Sum of Components" pricing must see its components'
     * already-updated selling prices before it recomputes, never the
     * reverse (nesting a combo inside a combo is rejected at creation,
     * so this two-pass order is always sufficient). A combo with a
     * deliberate "Custom Markup %" or "Custom Price" override is left
     * untouched by this action — both are a per-combo pricing decision,
     * not something a platform-wide markup action should silently
     * overwrite.
     */
    public function bulkMarkup(BulkMarkupRequest $request): JsonResponse
    {
        $markupPercent = (float) $request->validated('markup_percent');
        $changed = 0;
        $gameIds = [];

        DB::transaction(function () use ($markupPercent, &$changed, &$gameIds) {
            // ADR-126 F1: joki prices live only in joki's own tables.
            Package::query()->where('is_combo', false)->whereDoesntHave('game', fn ($q) => $q->joki())->chunkById(100, function ($packages) use ($markupPercent, &$changed, &$gameIds) {
                foreach ($packages as $package) {
                    $newStandardSellingPrice = $this->markup->calculateStandardSellingPrice($package->cost_price, $markupPercent);

                    if ($newStandardSellingPrice === $package->standard_selling_price && (float) $package->markup_percent === $markupPercent) {
                        continue;
                    }

                    PriceChangeLog::query()->create([
                        'price_sync_run_id' => null,
                        'package_id' => $package->id,
                        'old_cost_price' => $package->cost_price,
                        'new_cost_price' => $package->cost_price,
                        'old_standard_selling_price' => $package->standard_selling_price,
                        'new_standard_selling_price' => $newStandardSellingPrice,
                    ]);

                    $package->update([
                        'markup_percent' => $markupPercent,
                        'standard_selling_price' => $newStandardSellingPrice,
                    ]);

                    $changed++;
                    $gameIds[$package->game_id] = true;
                }
            });

            Package::query()->where('is_combo', true)
                ->whereNull('combo_override_price')
                ->whereNull('combo_override_markup_percent')
                ->chunkById(100, function ($combos) use (&$changed, &$gameIds) {
                    foreach ($combos as $combo) {
                        if (! $this->comboPricing->recomputeAndLog($combo, priceSyncRunId: null)) {
                            continue;
                        }

                        $changed++;
                        $gameIds[$combo->game_id] = true;
                    }
                });
        });

        GameController::forgetIndexCache();
        foreach (array_keys($gameIds) as $gameId) {
            GameController::forgetPackagesCache((int) $gameId);
        }

        return response()->json(['packages_updated' => $changed]);
    }

    private function brandingFor(Affiliate $affiliate): AffiliateBranding
    {
        return AffiliateBranding::query()->firstOrCreate(
            ['affiliate_id' => $affiliate->id],
            ['store_name' => $affiliate->business_name],
        );
    }

    private function footerFor(Affiliate $affiliate): AffiliateFooterSettings
    {
        return AffiliateFooterSettings::query()->firstOrCreate(['affiliate_id' => $affiliate->id]);
    }
}
