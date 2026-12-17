<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\SeoController as PublicSeoController;
use App\Http\Requests\Seo\UpdateSeoRegionTextRequest;
use App\Http\Requests\Seo\UpdateSeoSettingsRequest;
use App\Models\Affiliate;
use App\Models\AffiliateSeoSettings;
use App\Models\Game;
use App\Models\Redirect;
use App\Models\SeoRegionText;
use App\Services\Region\Region;
use Illuminate\Http\JsonResponse;

/**
 * ADR-029 decisions 2/4/6/10: the SEO page's "Global Settings"/"Meta
 * Templates" tabs (one table, decision 2) plus the Overview tab
 * (decision 4/addendum 2 decision 17 — a computed checklist +
 * recommendations + recent issues, never a weighted score). Same
 * admin.role:super_admin tier as Settings (decision 6 — no affiliate
 * self-service portal yet).
 */
class SeoController extends Controller
{
    public function overview(): JsonResponse
    {
        $affiliate = Affiliate::primary();

        // ADR-140 decision 8 and its 2026-12-17 addendum: one status per locale over
        // the tracked games (active, not noindex), the set the sitemap lists. The
        // per-game SEO overrides are exceptions and never count as "missing".
        $games = Game::query()->tracked()->with('contents')->get(['id']);
        $total = $games->count();
        $redirectCount = Redirect::query()->where('affiliate_id', $affiliate->id)->count();

        $byLocale = [];
        $recommendations = [];
        foreach (Region::locales() as $locale) {
            $byStatus = $games->countBy(fn (Game $game) => $game->contentStatus($locale));
            $regions = implode(', ', array_map(fn (Region $region) => $region->label(), Region::forLocale($locale)));
            $row = [
                'locale' => $locale,
                'regions' => $regions,
                'published' => $byStatus->get('published', 0),
                'draft' => $byStatus->get('draft', 0),
                'empty' => $byStatus->get('empty', 0),
            ];
            $byLocale[] = $row;

            if ($row['empty'] > 0) {
                $recommendations[] = [
                    'severity' => $locale === Region::MY->locale() ? 'warning' : 'info',
                    'message' => "{$row['empty']} active game(s) have no page content for {$regions}.",
                    'link' => "/admin/seo/games?filter={$locale}:empty",
                ];
            }
            if ($row['draft'] > 0) {
                $recommendations[] = [
                    'severity' => 'info',
                    'message' => "{$row['draft']} game(s) have a draft for {$regions} that is not published.",
                    'link' => "/admin/seo/games?filter={$locale}:draft",
                ];
            }
        }

        return response()->json([
            'games' => [
                'total' => $total,
                'by_locale' => $byLocale,
            ],
            'redirects' => ['total' => $redirectCount],
            'sitemap_url' => '/sitemap.xml',
            // addendum 2 decision 16: a status line, not a setting — the 6 static
            // routes plus one per tracked game. The optional pages (price list,
            // Game ID Checker, joki) depend on the brand and are not counted here.
            'sitemap_url_count' => 6 + $total,
            'recommendations' => $recommendations,
        ]);
    }

    public function settings(): JsonResponse
    {
        return response()->json($this->settingsFor(Affiliate::primary()));
    }

    public function updateSettings(UpdateSeoSettingsRequest $request): JsonResponse
    {
        $affiliate = Affiliate::primary();
        $settings = $this->settingsFor($affiliate);
        $settings->update($request->validated());
        PublicSeoController::forgetCache($affiliate->id);
        // crawler_default_disallow_paths lives here but is merged into
        // the /robots.txt response (PublicSeoController::robots()) —
        // that endpoint's own cache must also be invalidated on save,
        // not just this row's own cache keys.
        PublicSeoController::forgetRobotsCache();

        return response()->json($settings);
    }

    /**
     * ADR-154 PR 7b-3 addendum: each foreign region's SEO text, platform-wide
     * like Malaysia's. Always listed, so the text can be ready before a brand
     * switches the region on.
     */
    public function regions(): JsonResponse
    {
        return response()->json(array_map(fn (Region $region) => $this->regionText($region), self::foreignRegions()));
    }

    public function updateRegion(UpdateSeoRegionTextRequest $request, string $region): JsonResponse
    {
        $target = Region::tryFrom($region);
        abort_unless($target !== null && $target !== Region::MY, 404);

        $text = SeoRegionText::query()->firstOrNew(['region' => $target->value]);
        foreach (SeoRegionText::FIELDS as $field) {
            $value = $request->validated($field);
            $text->{$field} = is_string($value) && trim($value) !== '' ? $value : null;
        }
        $text->save();
        PublicSeoController::forgetCache(Affiliate::primary()->id);

        return response()->json($this->regionText($target));
    }

    /** @return list<Region> */
    private static function foreignRegions(): array
    {
        return array_values(array_filter(Region::cases(), fn (Region $region) => $region !== Region::MY));
    }

    /** @return array<string, string|null> */
    private function regionText(Region $region): array
    {
        $row = SeoRegionText::query()->where('region', $region->value)->first();

        return ['region' => $region->value, 'country' => $region->label()]
            + array_combine(SeoRegionText::FIELDS, array_map(fn (string $field) => $row?->{$field}, SeoRegionText::FIELDS));
    }

    private function settingsFor(Affiliate $affiliate): AffiliateSeoSettings
    {
        return AffiliateSeoSettings::query()->firstOrCreate(['affiliate_id' => $affiliate->id]);
    }
}
