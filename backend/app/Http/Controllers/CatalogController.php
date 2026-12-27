<?php

namespace App\Http\Controllers;

use App\Models\Affiliate;
use App\Models\AffiliateGame;
use App\Models\Game;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Package;
use App\Models\PlatformSettings;
use App\Services\Cache\NextRevalidation;
use App\Services\Catalog\AvailabilitySnapshot;
use App\Services\Catalog\PackageAvailability;
use App\Services\Membership\MembershipSessionTokenService;
use App\Services\Membership\MembershipStatus;
use App\Services\Membership\SellableMembershipPlans;
use App\Services\PlayerCheck\PublicPlayerCheckService;
use App\Services\Pricing\MembershipPricingService;
use App\Services\Pricing\PricingService;
use App\Services\Region\Region;
use App\Services\Reseller\ResellerCatalogService;
use App\Services\Reseller\ResellerPriceList;
use App\Support\BrandCapabilities;
use App\Support\StorefrontBrand;
use App\Support\StorefrontRegion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Public, guest-callable game/package catalog (ADR-011, same no-auth
 * reasoning as CheckoutController/PlayerValidationController) — the
 * storefront's real data source, replacing
 * storefront/src/lib/placeholder-data.ts (docs/prd.md §14/§15's NEXT
 * SESSION pointer, "public catalog endpoint").
 *
 * Deliberately a separate controller from GameController (admin-only,
 * `admin.role`-gated): mixing a public read path into an admin
 * controller risks a routing mistake exposing admin-only data. Never
 * returns cost_price/standard_selling_price/markup_percent/supplier_id/
 * supplier_package_ref (GameController::packages()'s own fields, the
 * platform's wholesale cost and margin) — only a computed
 * `selling_price_sen`, the same customer-facing price
 * CheckoutService prices an order at (PricingService, against the
 * Platform Owner Affiliate row, per ADR-013).
 *
 * Lookup is always by slug, not the admin routes' numeric `{id}` — the
 * storefront's own URLs (`/order/[slug]`) are slug-based, and slug is
 * the one identifier safe to expose publicly as a lookup key.
 */
class CatalogController extends Controller
{
    /** ADR-014: same 60s TTL/invalidate-on-write discipline as GameController. */
    private const CACHE_TTL_SECONDS = 60;

    public function __construct(
        private readonly PricingService $pricing,
        private readonly MembershipPricingService $membershipPricing,
        private readonly MembershipSessionTokenService $membershipSessionTokens,
        private readonly StorefrontBrand $storefrontBrand,
        private readonly PackageAvailability $availability,
        // ADR-154 2026-12-16 PR 7 addendum: the region prices and hides per request.
        private readonly StorefrontRegion $region,
        private readonly SellableMembershipPlans $membershipPlans,
    ) {}

    public function index(): JsonResponse
    {
        // ADR-060 PR-4c: `price_from_sen` is priced against the
        // `Host`-resolved brand's wholesale tier + markup, so the whole
        // listing is cached per brand. The primary brand keeps its own
        // id-keyed entry — one code path, no bare-key special case.
        $brandId = $this->storefrontBrand->get()->id;

        $games = Cache::tags(['catalog.index', "catalog.index.brand.{$brandId}"])->remember(
            self::indexCacheKey($brandId, $this->region->region()),
            self::CACHE_TTL_SECONDS,
            function () {
                $games = Game::query()
                    ->where('is_active', true)
                    ->whereNotIn('id', $this->hiddenGameIds())
                    ->with(['packages' => fn ($query) => $query->where('is_active', true), 'contents'])
                    ->orderBy('sort_order')
                    ->orderBy('name')
                    ->get();
                // ADR-147: one cutoff snapshot for the whole index, not one per game.
                $availability = $this->availability->snapshot($games->flatMap->packages);

                return $games->map(fn (Game $game) => $this->publicGameSummary($game, $availability))->all();
            },
        );

        // ADR-154 2026-12-14 4c addendum, decision 3: money objects after the cache, in the request's region.
        return response()->json(array_map(fn (array $game) => $this->region->withMoney($game, ['price_from_sen']), $games));
    }

    /**
     * ADR-060 PR-5: the storefront `proxy.ts` asks this per host and region; the
     * `storefront.brand` middleware already answered a coded 404 for an unknown
     * host or a region the brand does not sell in. ADR-140 2026-12-17 addendum
     * (2), decision 3: it also names what the brand serves here, so the proxy
     * answers a real 404 for any other game, check-id family or feature page.
     * The same rules as the pages: `findActiveGame()`, the families the
     * Game ID Checker lists, and `BrandCapabilities`.
     */
    public function storefrontStatus(BrandCapabilities $capabilities, PublicPlayerCheckService $playerChecks): JsonResponse
    {
        $brand = $this->storefrontBrand->get();

        return response()->json([
            'ok' => true,
            'served' => [
                'games' => Game::query()->where('is_active', true)->whereNotIn('id', $this->hiddenGameIds())->orderBy('slug')->pluck('slug')->all(),
                'check_id' => array_column($playerChecks->families($brand), 'slug'),
                'capabilities' => $capabilities->of($brand),
            ],
        ]);
    }

    public function show(string $slug): JsonResponse
    {
        $game = $this->findActiveGame($slug);

        if ($game === null) {
            return response()->json(['message' => 'Game not found.'], 404);
        }

        return response()->json($this->publicGameDetail($game));
    }

    public function packages(string $slug, Request $request): JsonResponse
    {
        $game = $this->findActiveGame($slug);

        if ($game === null) {
            return response()->json(['message' => 'Game not found.'], 404);
        }

        // ADR-061 decision 4: Membership is live only when the global
        // kill-switch AND this storefront's own toggle are both on.
        // ADR-060 PR-4c: the brand is resolved per `Host` — its own
        // wholesale tier + markup drive `selling_price_sen` below.
        $affiliate = $this->storefrontBrand->get();
        // ADR-125 decision 37: a game with member pricing off shows no
        // member price, matching what checkout charges.
        $membershipEnabled = $affiliate->membershipEnabledEffective() && $game->memberPricingApplies();

        // Resolved once per request, outside the cache closure below —
        // a decrypt + one indexed Membership lookup, not worth caching
        // itself, and it must run on every request since it identifies
        // *this* caller, unlike the shared anchor price the closure
        // computes. A missing/unresolvable/lapsed token falls back to
        // null, same silent fallback CheckoutController::
        // resolveMembershipId() already uses — not an error.
        $membership = $membershipEnabled ? $this->resolveMembership($request, $affiliate->id) : null;
        $memberPlan = $membership?->membershipPlan;
        // ADR-027 2026-12-07 addendum, decision 4: the visitor's anchor is the
        // best tier within its full quota; a member's is their own remaining quota.
        // ADR-154 2026-12-16 PR 7 addendum, point 8: the anchor is a plan sold in this region.
        $anchorPlan = $memberPlan ?? ($membershipEnabled ? $this->membershipPlans->in($this->region->currency())->sortByDesc('discount_percent')->first() : null);
        // The same quota rule checkout prices with (`RegionPrice::memberQuotaInMyr()`);
        // a closed region shows no price, so no member price either.
        $price = $this->region->isOpen() ? $this->region->price() : null;
        $quotaSen = match (true) {
            $price === null => null,
            $membership !== null => $price->memberQuotaInMyr($membership),
            $anchorPlan !== null => $price->planQuotaInMyr($anchorPlan),
            default => null,
        };

        $packages = Cache::store(config('cache.catalog_packages_store'))
            // ADR-060 PR-6: the per-brand tag lets an affiliate's markup
            // change flush only its own brand's package prices, never the
            // whole catalog.
            ->tags(['catalog.packages', "catalog.packages.game.{$game->id}", "catalog.packages.brand.{$affiliate->id}"])
            ->remember(
                self::packagesCacheKey($game->id, $memberPlan?->id, $affiliate->id, $this->region->region()),
                self::CACHE_TTL_SECONDS,
                // The caller's own tier when this request carried a valid
                // membership session token; otherwise the anonymous "best
                // tier" anchor (ADR-027's 2026-08-29 addendum, decision 21) —
                // never a mix of the two within one cached entry. The
                // full member price is cached; the quota is applied below.
                function () use ($game, $anchorPlan, $memberPlan) {
                    return $this->dedupByDenomination(
                        $game->packages()
                            ->where('is_active', true)
                            ->get(),
                    )
                        ->map(fn (Package $package) => $this->publicPackage($package, $anchorPlan, $memberPlan !== null))
                        ->all();
                },
            );

        return response()->json(array_map(
            fn (array $package) => $this->region->withMoney($this->withinQuota($package, $quotaSen), ['selling_price_sen', 'member_price_sen']),
            $packages,
        ));
    }

    /**
     * ADR-027 2026-12-07 addendum, decision 4: the card shows what checkout
     * charges (`MembershipPricingService::priceWithinQuota()`, the same
     * function `OrderPricingResolver` uses); nothing when no saving is left.
     *
     * @param  array<string, mixed>  $package
     * @return array<string, mixed>
     */
    private function withinQuota(array $package, ?int $quotaSen): array
    {
        if (! isset($package['member_price_sen'])) {
            return $package;
        }

        $quote = $this->membershipPricing->priceWithinQuota($package['selling_price_sen'], $package['member_price_sen'], (int) $quotaSen);
        if ($quote === null) {
            unset($package['member_price_sen'], $package['member_price_personalized']);

            return $package;
        }

        return ['member_price_sen' => $quote['price_sen']] + $package;
    }

    /**
     * Mirrors CheckoutController::resolveMembershipId's own token
     * resolution (same MembershipSessionTokenService, same
     * Active+unexpired check) but returns the member's own
     * MembershipPlan so publicPackage() can price against their real
     * tier instead of the anonymous "best tier" anchor — the bug this
     * method fixes: a Tier 1 member was always shown Tier 2's anchor
     * price pre-payment, even though CheckoutService already charged
     * them correctly at Tier 1 (docs/adr.md ADR-027).
     */
    private function resolveMembership(Request $request, int $affiliateId): ?Membership
    {
        $token = $request->bearerToken();

        if ($token === null) {
            return null;
        }

        $session = $this->membershipSessionTokens->resolve($token);

        // ADR-061 decision 5: a token from another brand's storefront is
        // ignored here — the caller falls back to the anonymous anchor
        // price, same as an unauthenticated request.
        if ($session === null || $session['affiliate_id'] !== $affiliateId) {
            return null;
        }

        return Membership::query()
            ->where('affiliate_id', $affiliateId)
            ->where('email', $session['email'])
            ->where('status', MembershipStatus::Active)
            ->where('expires_at', '>=', now())
            ->with('membershipPlan')
            ->first();
    }

    private function findActiveGame(string $slug): ?Game
    {
        return Game::query()
            ->where('slug', $slug)
            ->where('is_active', true)
            ->whereNotIn('id', $this->hiddenGameIds())
            ->with('contents')
            ->first();
    }

    /**
     * ADR-060 PR-6: game ids the `Host`-resolved brand has explicitly
     * turned off (`affiliate_game.is_visible = false`). Absent row =
     * visible, so this is the whole exclusion set. Memoised per request.
     * The primary brand has no such rows — its storefront always shows
     * the full catalog.
     *
     * @var list<int>|null
     */
    /** @var array<string, list<int>> per brand and region, so a reused controller never carries one into the next */
    private array $hiddenGameIds = [];

    /**
     * @return list<int>
     */
    private function hiddenGameIds(?Region $region = null): array
    {
        $brandId = $this->storefrontBrand->get()->id;
        $region ??= $this->region->region();

        return $this->hiddenGameIds["{$brandId}.{$region->value}"] ??= AffiliateGame::hiddenGameIdsFor($brandId, $region);
    }

    /**
     * @return array<string, mixed>
     */
    private function publicGameSummary(Game $game, AvailabilitySnapshot $availability): array
    {
        // ADR-147: "from" is the cheapest package the listing actually shows.
        $listed = $this->dedupByDenomination($game->packages->where('is_active', true), $availability);
        $cheapest = $listed->isEmpty() ? null : $listed->min(
            fn (Package $package) => $this->sellingPriceSen($package),
        );

        return [
            'id' => $game->id,
            'slug' => $game->slug,
            'name' => $game->name,
            'category' => $game->category,
            'image_url' => $game->image_url,
            'banner_url' => $game->banner_url,
            'extra_field' => $game->validation_rules['extra_field'] ?? null,
            'player_validator_enabled' => $game->player_validator_enabled,
            'price_from_sen' => $cheapest,
            // ADR-140 decision 4: the sitemap and llms.txt read the listing,
            // and leave a noindex game out of both.
            'no_index' => $game->no_index,
            // ADR-140 decision 7: the summary and the publish date (the sitemap's
            // lastmod) travel only for a published game on the primary brand.
            ...$this->contentListFields($game),
            // Cast to a plain string, never left as a Carbon instance:
            // this app's `database` cache store corrupts any raw
            // object nested in a cached value on the next read
            // (confirmed live, see HeroSlideController's doc comment)
            // — a plain array of scalars is not, on its own, enough if
            // one of those "scalars" is secretly still a Carbon object.
            'created_at' => $game->created_at?->toISOString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function publicGameDetail(Game $game): array
    {
        return [
            'id' => $game->id,
            'slug' => $game->slug,
            'name' => $game->name,
            'category' => $game->category,
            'image_url' => $game->image_url,
            'banner_url' => $game->banner_url,
            'extra_field' => $game->validation_rules['extra_field'] ?? null,
            // ADR-097 decision 9/17 — flat sibling of extra_field, not
            // nested (the Reseller API's own checkout_input object is
            // a separately-designed public contract, decision 22).
            // null/empty preserves today's free-text <input> exactly.
            'zone_options' => $game->zoneOptions(),
            // ADR-097 2026-10-05 addendum, decision 34.
            'player_id_format' => $game->playerIdFormat(),
            'player_validator_enabled' => $game->player_validator_enabled,
            // ADR-125 decision 6: a login game's form (empty for a UID
            // game). Labels, types and flags only, never a value.
            'credential_fields' => $game->credentialFields(),
            // ADR-124 decision 8: the consent box shows the same text the
            // order snapshots at checkout.
            'credential_consent_text' => $game->isLoginGame() ? PlatformSettings::current()->credential_consent_text : null,
            // ADR-109 decisions 11/12 — flat siblings, same shape as
            // extra_field/zone_options above. important_notes/
            // description gate the storefront's auto-open modal;
            // delivery_mode/delivery_subtext feed ProductHeaderCard's
            // badge, which used to hardcode this for every game.
            'description' => $game->description,
            'important_notes' => $game->important_notes ?? [],
            'delivery_mode' => $game->delivery_mode,
            'delivery_subtext' => $game->effectiveDeliverySubtext(),
            'seo_title' => $game->seo_title,
            'seo_description' => $game->seo_description,
            'seo_og_image' => $game->seo_og_image,
            'schema_brand' => $game->schema_brand,
            'schema_category' => $game->schema_category,
            'no_index' => $game->no_index,
            // ADR-154 2026-12-16 PR 7b addendum, point 9: the brand's regions that sell
            // this game, for `hreflang`, by the same rule as the catalog.
            'regions' => array_values(array_map(
                fn (Region $region) => $region->value,
                array_filter(
                    Region::cases(),
                    fn (Region $region) => $this->storefrontBrand->get()->sellsIn($region)
                        && ! in_array($game->id, $this->hiddenGameIds($region), true),
                ),
            )),
            // ADR-140 decision 7 (2026-12-17 addendum): absent unless primary brand and the region's locale is published.
            ...$this->contentDetailFields($game),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function contentListFields(Game $game): array
    {
        $content = $game->publishedContentFor($this->storefrontBrand->get(), $this->region->region());

        return $content === null ? [] : [
            'content_summary' => $content['summary'],
            'content_published_at' => $content['published_at'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function contentDetailFields(Game $game): array
    {
        $content = $game->publishedContentFor($this->storefrontBrand->get(), $this->region->region());

        return $content === null ? [] : ['content' => $content];
    }

    /**
     * ADR-027's 2026-08-29 addendum, decisions 20/21: `member_price_sen`
     * reflects the caller's own tier when `$isPersonalized`, otherwise
     * the best-value tier (highest discount_percent) as an anonymous
     * anchor — and is omitted entirely, never `null`, when the kill
     * switch is off or no membership tier is configured, matching this
     * codebase's narrow-public-response-shape discipline (backend/AGENTS.md).
     *
     * @return array<string, mixed>
     */
    private function publicPackage(Package $package, ?MembershipPlan $anchorPlan, bool $isPersonalized = false): array
    {
        $data = [
            'id' => $package->id,
            'name' => $package->name,
            'selling_price_sen' => $this->sellingPriceSen($package),
            'has_denomination' => $package->denomination !== null,
            'has_catalog_code' => $package->catalog_code !== null,
        ];

        if ($anchorPlan !== null) {
            $data['member_price_sen'] = $this->membershipPricing->calculateMemberPrice(
                $package->cost_price,
                (float) $package->markup_percent,
                (float) $anchorPlan->discount_percent,
            );

            // Only true when `anchorPlan` is this specific caller's own
            // resolved tier (a valid session token) — never for the
            // anonymous "best tier" anchor. The storefront uses this to
            // decide whether member_price_sen is safe to treat as the
            // customer's real payable total before payment, or only a
            // display-only savings hint (PackageGrid's own comment).
            if ($isPersonalized) {
                $data['member_price_personalized'] = true;
            }
        }

        return $data;
    }

    /**
     * ADR-034: among active packages sharing a (game_id, denomination)
     * equivalence key, keep only the cheapest — the same product sold
     * by two suppliers must never let the client pick the pricier one
     * (ORD-9, price is always server-computed).
     *
     * ADR-075's catalog-code addendum (2026-09-04) extends this with a
     * second, independent equivalence key, `catalog_code` — the same
     * dedup rule applied to bundle/pass packages (which never carry a
     * `denomination`, ADR-034), grouped separately so the two key
     * spaces can never collide with each other. A package with
     * neither key set is never grouped — it stays its own row,
     * matching ADR-034's original "never dedup null" intent.
     *
     * @param  Collection<int, Package>  $packages
     * @return Collection<int, Package>
     */
    private function dedupByDenomination($packages, ?AvailabilitySnapshot $availability = null)
    {
        // ADR-147 decision 6: the shared pick, a sibling outside its cutoff
        // first, then this brand's selling price.
        $availability ??= $this->availability->snapshot($packages);

        // ADR-104 2026-11-03 addendum: Package::productKey() is the one
        // definition of "the same product" (denomination, else catalog
        // code, else the package alone), shared with Reports.
        return $packages
            ->groupBy(fn (Package $package) => $package->productKey())
            ->map(fn ($group) => $availability->cheapest($group, fn (Package $package) => $this->sellingPriceSen($package)))
            ->values()
            ->sortBy([
                // ADR-034 follow-up (founder feedback, 2026-08-25):
                // smallest denomination first reads as cheapest-first
                // to a customer, sorting numerically rather than
                // alphabetically-by-name. Packages without a curated
                // denomination (including every catalog_code-deduped
                // bundle/pass) sort last, by name — same ordering
                // GameController::packages() already applies admin-side.
                fn (Package $a, Package $b) => ($a->denomination === null ? 1 : 0) <=> ($b->denomination === null ? 1 : 0),
                fn (Package $a, Package $b) => $a->denomination <=> $b->denomination,
                fn (Package $a, Package $b) => strcmp($a->name, $b->name),
            ])
            ->values();
    }

    /**
     * ADR-060 PR-4c: the customer-facing price for the `Host`-resolved
     * storefront brand. `calculateForAffiliate` with a null
     * `storefrontPriceTerms()` tier (primary brand / lapsed tier) is
     * byte-identical to the old `calculate()` — the primary storefront's
     * listing does not shift by a sen (ADR-060 PR-4b).
     */
    private function sellingPriceSen(Package $package): int
    {
        $terms = $this->storefrontBrand->get()->storefrontPriceTerms();

        return $this->pricing->calculateForAffiliate(
            $package->cost_price,
            $package->standard_selling_price,
            $terms['tier'],
            $terms['markup'],
        )->sellingPrice;
    }

    /**
     * ADR-014 invalidation seam, extended: GameController::
     * forgetIndexCache()/forgetPackagesCache() already run at every
     * write that changes what these listings show — this just adds
     * the public cache keys to those same, single choke points rather
     * than scattering new invalidation calls across GameController/
     * PackageController/SupplierProductController.
     *
     * ADR-071 PR2: these choke points also purge the storefront's
     * Next.js `catalog` Data-Cache tag (`NextRevalidation::purge()`).
     *
     * ADR-060 PR-4c: the index listing is cached per storefront brand
     * (`price_from_sen` varies by the brand's wholesale tier + markup).
     * The default `database` cache store has no tag support, so a single
     * price/game edit clears every brand's entry by looping the ids —
     * a handful of `forget()`s on a rare admin write, not a hot path.
     *
     * ADR-060 PR-6: a per-brand config change (an affiliate's catalog
     * toggle, markup, or branding save) knows its own brand id and
     * passes it — only that brand's entry is cleared, not all of them.
     */
    public static function forgetIndexCache(?int $brandId = null): void
    {
        if ($brandId !== null) {
            Cache::tags(["catalog.index.brand.{$brandId}"])->flush();
        } else {
            Cache::tags(['catalog.index'])->flush();
        }

        // ADR-077 PR-5: the reseller API/Bot "price list"
        // (ResellerCatalogService::listAvailable(), 60s cache) is
        // brand- and tier-independent — one global key — but it shows the
        // same packages this index does, so it goes stale on the same
        // writes. Every catalog write path (package edit, game edit,
        // price sync, supplier bulk-deactivate) already funnels through
        // here, so this one forget covers all of them; the brand id is
        // irrelevant to it.
        Cache::forget(ResellerCatalogService::CACHE_KEY);

        // A1 hardening (2026-09-10 reseller-family audit): the per-tier
        // priced catalog built on top of listAvailable() above goes stale
        // on the same writes — flush every tier's cached entry at once.
        ResellerPriceList::forget();

        NextRevalidation::purge();
    }

    public static function forgetPackagesCache(int $gameId, bool $withIndex = true): void
    {
        // ADR-027's 2026-08-29 addendum, decision 18: this cache moved to
        // its own scoped, tagged store (config('cache.catalog_packages_store'))
        // — a plain Cache::forget() on the default store (or even the
        // right store without the same ->tags() call) would silently
        // miss it, since a tagged entry's real storage key is namespaced
        // by the tag, not the same key Cache::forget() would look up bare.
        //
        // A single package/price edit can change the anonymous anchor
        // key AND every per-tier personalized key for this game at once
        // (member pricing is derived from the same package row) — flush
        // the whole per-game tag rather than a single forget(key) call,
        // so every cached variant for this game is covered, not just
        // the anonymous one.
        // The per-game tag covers every brand's entry at once — brand is
        // in the cache KEY, not the tag set, so one flush per game still
        // reaches all of them (ADR-060 PR-4c).
        Cache::store(config('cache.catalog_packages_store'))
            ->tags(["catalog.packages.game.{$gameId}"])
            ->flush();

        if ($withIndex) {
            // A package price/status change also changes the index's
            // per-game price_from_sen — the index cache must go too.
            self::forgetIndexCache();
        }
    }

    /**
     * Decision 18: a membership_plans edit (or the kill switch) changes
     * every game's packages at once, unlike a single package/markup
     * edit — one tagged flush instead of looping every Game ID.
     */
    public static function forgetPackagesCacheForMembership(): void
    {
        Cache::store(config('cache.catalog_packages_store'))->tags(['catalog.packages'])->flush();
        NextRevalidation::purge();
    }

    /**
     * ADR-060 PR-6: an affiliate's own `markup_pct` change re-prices
     * every package on THEIR storefront and nothing else — flush only
     * this brand's per-brand tag (+ its index entry), never the whole
     * `catalog.packages` tag.
     */
    public static function forgetCacheForBrand(int $brandId): void
    {
        Cache::store(config('cache.catalog_packages_store'))
            ->tags(["catalog.packages.brand.{$brandId}"])
            ->flush();
        self::forgetIndexCache($brandId);
    }

    /** The region is in the key: it hides games (login top-up) and picks the anchor plan. Malaysia keeps its key. */
    private static function indexCacheKey(int $brandId, Region $region): string
    {
        return "catalog.public.games.index.brand.{$brandId}".self::regionSuffix($region);
    }

    private static function packagesCacheKey(int $gameId, ?int $membershipPlanId, int $brandId, Region $region): string
    {
        $key = "catalog.public.games.{$gameId}.brand.{$brandId}.packages".self::regionSuffix($region);

        return $membershipPlanId !== null ? "{$key}.tier.{$membershipPlanId}" : $key;
    }

    private static function regionSuffix(Region $region): string
    {
        return $region === Region::MY ? '' : '.region.'.$region->value;
    }
}
