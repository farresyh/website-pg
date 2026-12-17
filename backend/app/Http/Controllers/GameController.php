<?php

namespace App\Http\Controllers;

use App\Http\Requests\Games\ReorderGamesRequest;
use App\Http\Requests\Games\StoreLoginGameRequest;
use App\Http\Requests\Games\UpdateGameCredentialSchemaRequest;
use App\Http\Requests\Games\UpdateGameRequest;
use App\Models\Game;
use App\Models\Order;
use App\Models\OrderCredential;
use App\Models\Package;
use App\Models\SupplierProduct;
use App\Services\Catalog\GameFulfilmentRule;
use App\Services\Seo\IndexNow;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * GAME-1..5/6: Admin's Games & Packages management, and also the "link
 * to an existing Game" picker in the Price Sync Stage 2 promote flow
 * (SupplierProductController) — shared, not Admin- or
 * Middleware-specific data. GAME-9..11 (bulk sync/price actions —
 * already covered by Product Manager's own flow) and
 * supplier_mappings/validation_rules/SEO field editing stay out of
 * scope for this pass.
 */
class GameController extends Controller
{
    /**
     * ADR-014: 60s TTL, invalidated immediately on any write that
     * changes what these two listings show (see forgetIndexCache()/
     * forgetPackagesCache() and every call site of those). Pricing and
     * checkout are never cached — only these read-listing endpoints.
     */
    private const CACHE_TTL_SECONDS = 60;

    /**
     * `status` — `active`/`inactive`, omit for all (GAME-2). Only the
     * unfiltered listing (no search/status) is cached — a filtered
     * admin search goes straight to the DB rather than growing the
     * cache with one entry per distinct search string.
     */
    public function index(Request $request): JsonResponse
    {
        $search = $request->query('search');
        $status = $request->query('status');

        if ($search === null && $status === null) {
            return response()->json(Cache::remember(
                'catalog.games.index',
                self::CACHE_TTL_SECONDS,
                // ->toArray(), not the raw Collection: this app's
                // `database` cache store corrupts a cached value that
                // still has real objects (Models, Carbon dates) nested
                // inside it on the next read — confirmed live, see
                // CatalogController's/HeroSlideController's doc
                // comments for the full story. ->toArray() also
                // flattens every date attribute to a plain string.
                fn () => Game::query()->withCount('packages')->orderBy('sort_order')->orderBy('name')->get()->toArray(),
            ));
        }

        $query = Game::query()->withCount('packages');

        if ($search) {
            $query->where('name', 'like', "%{$search}%");
        }

        if ($status) {
            $query->where('is_active', $status === 'active');
        }

        return response()->json($query->orderBy('sort_order')->orderBy('name')->get());
    }

    /**
     * GAME-6 — admin drag-drop reorder. `game_ids` is the complete new
     * front-to-back order; `sort_order` is written as each id's
     * position in that array (0-based), matching `Package.sort_order`'s
     * own convention. Mirrors `SettingsController::bulkMarkup()`'s
     * shape (validated request, one DB::transaction, cache
     * invalidation after commit) rather than inventing a new one.
     */
    public function reorder(ReorderGamesRequest $request): JsonResponse
    {
        $gameIds = $request->validated('game_ids');

        DB::transaction(function () use ($gameIds) {
            foreach ($gameIds as $position => $gameId) {
                Game::query()->whereKey($gameId)->update(['sort_order' => $position]);
            }
        });

        self::forgetIndexCache();

        return response()->json(['games_reordered' => count($gameIds)]);
    }

    public function show(Game $game): JsonResponse
    {
        return response()->json($game->loadCount('packages'));
    }

    /**
     * ADR-125 decision 33: a login game, created with its credential
     * schema. Inactive until the admin adds manual packages and turns it
     * on; `validation_rules` holds the schema alone.
     */
    public function store(StoreLoginGameRequest $request): JsonResponse
    {
        $data = $request->validated();

        $game = Game::query()->create([
            'name' => $data['name'],
            'slug' => $data['slug'] ?? Game::uniqueSlug($data['name']),
            'category' => $data['category'] ?? null,
            'description' => $data['description'] ?? null,
            'delivery_mode' => 'manual',
            'delivery_subtext' => $data['delivery_subtext'],
            'member_pricing_enabled' => $data['member_pricing_enabled'],
            'is_active' => false,
            'validation_rules' => ['credential_fields' => GameFulfilmentRule::normalizeSchema($data['credential_fields'])],
        ]);
        self::forgetIndexCache();

        return response()->json($game->loadCount('packages'), 201);
    }

    /**
     * ADR-125 decision 46: a login game's `validation_rules` is replaced
     * whole, dropping UID-only keys (`extra_field`, `zone_options`,
     * `player_id_format`, separator); an empty schema turns it back into a
     * UID game with no rules.
     */
    public function updateCredentialSchema(UpdateGameCredentialSchemaRequest $request, Game $game): JsonResponse
    {
        $fields = (array) $request->validated('credential_fields');

        $game->update(['validation_rules' => $fields === []
            ? null
            : ['credential_fields' => GameFulfilmentRule::normalizeSchema($fields)]]);
        self::forgetIndexCache();
        self::forgetPackagesCache($game->id);

        return response()->json($game);
    }

    public function update(UpdateGameRequest $request, Game $game): JsonResponse
    {
        $game->update($request->validated());
        if ($game->wasChanged('credential_max_days')) {
            OrderCredential::refreshExpiry($game->id);
        }
        // ADR-140 2026-12-17 addendum (2), decision 8: a page appeared, went, or moved.
        if ($game->wasChanged(['is_active', 'slug'])) {
            IndexNow::submit(array_values(array_unique(['/order/'.$game->getOriginal('slug'), '/order/'.$game->slug])));
        }
        self::forgetIndexCache();
        // ADR-125 decision 37: the packages listing carries
        // `member_price_sen`, so a member-pricing switch must not wait out
        // the cache.
        self::forgetPackagesCache($game->id);

        return response()->json($game);
    }

    /**
     * ADR-119 2026-11-05 addendum: a game with order history is never
     * deleted (the schema restricts it; this only explains the refusal).
     * An unused game goes with its packages in one transaction: combos
     * first (always same-game, and their components are restricted), then
     * the rest. Its Product Manager groups are unlinked (SET NULL).
     */
    public function destroy(Game $game): JsonResponse
    {
        $refusal = ValidationException::withMessages(['game' => ['This game has order history and cannot be deleted. Deactivate it instead.']]);

        if (Order::query()->where('game_id', $game->id)->orWhereIn('package_id', $game->packages()->select('id'))->exists()) {
            throw $refusal;
        }

        try {
            DB::transaction(function () use ($game) {
                $game->packages()->where('is_combo', true)->delete();
                $game->packages()->delete();
                $game->delete();
            });
        } catch (QueryException $e) {
            // An order placed since the check: the restrict rolled it all back.
            throw $e->getCode() === '23000' ? $refusal : $e;
        }

        self::forgetIndexCache();
        self::forgetPackagesCache($game->id);

        return response()->json(null, 204);
    }

    /**
     * Powers the "Catalog" tab in Price Sync Stage 2's category-group
     * screen, and the Admin Games & Packages detail view — every
     * Package already promoted under this Game.
     *
     * `supplier_active` (founder revision, 2026-07-25): a read-only
     * indicator — has the supplier turned this item off on their own
     * side since it was promoted? Matches the legacy reference
     * system's "tidak aktif" badge, distinct from `is_active` (our own
     * on/off control). Display only for now; the actual reactivation
     * review workflow (SYNC-5/6) is deliberately deferred to the
     * dedicated Price Sync feature (docs/prd.md §14), not built here.
     */
    public function packages(Game $game): JsonResponse
    {
        $packages = Cache::remember(
            self::packagesCacheKey($game->id),
            self::CACHE_TTL_SECONDS,
            function () use ($game) {
                // ADR-034 follow-up (founder feedback, 2026-08-25):
                // smallest denomination first reads as cheapest-first
                // to an admin, and sorts numerically rather than the
                // previous alphabetical-by-name (which put "10209
                // Diamonds" before "1192 Diamonds"). Packages without
                // a curated denomination yet sort last, by name.
                // 2026-10-09: supplier variants of one denomination go
                // cheapest cost first; in the no-denomination tail name
                // still leads (the CASE) and cost only orders same-name
                // variants.
                $packages = $game->packages()
                    ->orderByRaw('denomination IS NULL')
                    ->orderBy('denomination')
                    ->orderByRaw('CASE WHEN denomination IS NULL THEN name END')
                    ->orderBy('cost_price')
                    ->orderBy('name')
                    ->get();

                $supplierStatuses = SupplierProduct::query()
                    ->whereIn('external_ref', $packages->pluck('supplier_package_ref'))
                    ->get(['supplier_id', 'external_ref', 'status_raw'])
                    ->keyBy(fn (SupplierProduct $p) => "{$p->supplier_id}:{$p->external_ref}");

                $packages->each(function (Package $package) use ($supplierStatuses) {
                    $status = $supplierStatuses->get("{$package->supplier_id}:{$package->supplier_package_ref}");
                    $package->supplier_active = $status?->status_raw === 'active';

                    // ADR-094 Phase 4: this per-game listing is also
                    // the combo composition/churn-guard data source —
                    // a combo row's own components (name/denomination/
                    // active), and every ordinary row's
                    // active_combo_dependents (which combos would be
                    // cascade-deactivated if this one were switched
                    // off, decision 13's admin-panel warning). Same
                    // N+1-but-small-dataset tradeoff this method
                    // already made for supplier_active above — one
                    // game's package list, not a bulk endpoint.
                    // Plain arrays, not raw Eloquent Collections — same
                    // "cache values are plain arrays" convention
                    // this whole cached closure follows for $packages
                    // itself (AGENTS.md).
                    $package->components = $package->is_combo
                        ? $package->components()
                            ->get(['packages.id', 'packages.name', 'packages.denomination', 'packages.cost_price', 'packages.standard_selling_price', 'packages.is_active', 'packages.supplier_package_ref'])
                            ->map(fn (Package $c) => [
                                'id' => $c->id,
                                'name' => $c->name,
                                'denomination' => $c->denomination,
                                'cost_price' => $c->cost_price,
                                'standard_selling_price' => $c->standard_selling_price,
                                'is_active' => $c->is_active,
                                'supplier_package_ref' => $c->supplier_package_ref,
                                'quantity' => $c->pivot->quantity,
                            ])->values()->all()
                        : [];
                    $package->active_combo_dependents = $package->partOfCombos()
                        ->where('packages.is_active', true)
                        ->get(['packages.id', 'packages.name'])
                        ->map(fn (Package $c) => ['id' => $c->id, 'name' => $c->name])
                        ->values()->all();
                });

                // ->toArray(), not the raw Collection — same
                // database-cache-store corruption reason as index()
                // above.
                return $packages->toArray();
            },
        );

        return response()->json($packages);
    }

    /**
     * ADR-014 invalidation seam: called by GameController itself and
     * by PackageController/SupplierProductController — any write that
     * changes what index()/packages() return. Public + static rather
     * than an injected cache-service dependency: this is cheap,
     * stateless, and used from three different controllers, so a full
     * service class would be indirection with no second adapter to
     * justify it (codebase-design: "one adapter means a hypothetical
     * seam").
     */
    public static function forgetIndexCache(): void
    {
        Cache::forget('catalog.games.index');
        CatalogController::forgetIndexCache();
    }

    public static function forgetPackagesCache(int $gameId, bool $withIndex = true): void
    {
        Cache::forget(self::packagesCacheKey($gameId));
        CatalogController::forgetPackagesCache($gameId, $withIndex);
    }

    private static function packagesCacheKey(int $gameId): string
    {
        return "catalog.games.{$gameId}.packages";
    }
}
