<?php

namespace App\Services\NightMarket;

use App\Models\Affiliate;
use App\Models\AffiliateGame;
use App\Models\Game;
use App\Models\Order;
use App\Models\Package;
use App\Services\Catalog\PackageAvailability;
use App\Services\Order\DeliveryStatus;
use App\Services\Region\Region;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * ADR-141 decisions 8–11 and the 2026-11-27 PR 3a defaults: which packages a
 * verified email is dealt this week, and at what cut. It only chooses; the
 * cards are stored by NightMarketCards.
 *
 *  - Pool: the email's Delivered orders on every owned brand over 90 days,
 *    shared out by game (one card per game first, at most four games, the
 *    rest by share). No history: the customer picks a game and gets its
 *    best sellers.
 *  - Inside a game: the customer's own most-bought products first, then the
 *    owned brands' best sellers, then the cheapest.
 *  - One upsize card: the next package by price above the customer's
 *    most-bought one, in their top game, and, when that game has room, one
 *    "try this" card: a best seller there they never bought.
 *  - A newcomer gets four of the picked game's top eight best sellers, at
 *    random, so two newcomers rarely share a set.
 *  - Only the package the storefront lists for a product (the same pick as
 *    CatalogController::dedupByDenomination), never joki, a login top-up, a
 *    game hidden on the brand, or a package saving under the minimum.
 *  - The cut is drawn in 5% steps; an email with no Delivered order ever
 *    gets only the shallow half of the range.
 */
final class NightMarketDealer
{
    public const CARDS = 4;

    private const MAX_GAMES = 4;

    private const HISTORY_DAYS = 90;

    private const CUT_STEP = 50;

    /** A newcomer's four cards are drawn from the game's top eight best sellers. */
    private const NEWCOMER_POOL = 8;

    /** The "try this" card is drawn from the top game's four best sellers the customer never bought. */
    private const TRY_POOL = 4;

    public function __construct(private readonly PackageAvailability $availability) {}

    /**
     * @param  list<string>  $exclude  product keys never to deal (cards kept through a reroll)
     * @param  list<string>  $avoid  product keys to deal only when nothing else is left (cards a reroll replaced)
     * @return list<array{package: Package, cut_permille: int, is_upsize: bool, kind: string}>|null null: no history, a game must be picked
     */
    public function deal(Affiliate $brand, string $email, NightMarketTerms $terms, int $count = self::CARDS, ?int $pickedGameId = null, array $exclude = [], array $avoid = [], bool $allowUpsize = true): ?array
    {
        $deep = $this->delivered($email)->exists();
        $history = $this->delivered($email)
            ->where('created_at', '>=', now()->subDays(self::HISTORY_DAYS))
            ->with('package:id,game_id,denomination,catalog_code')
            ->get(['id', 'game_id', 'package_id']);

        $mine = $history->filter(fn (Order $o) => $o->package !== null)->countBy(fn (Order $o) => $o->package->productKey());
        $gameShare = $history->countBy('game_id');
        $listed = $this->listed($brand, $gameShare->keys()->push($pickedGameId)->filter()->all());
        $eligible = $listed->map(fn (Collection $packages) => $packages->filter(fn (Package $p) => $this->highestQuote($p, $terms, $deep) !== null));

        $games = $gameShare->filter(fn (int $n, int $gameId) => $eligible->get($gameId, collect())->isNotEmpty())
            ->sortDesc()
            ->take(self::MAX_GAMES);

        $fromHistory = $games->isNotEmpty();
        if (! $fromHistory) {
            if ($pickedGameId === null || $eligible->get($pickedGameId, collect())->isEmpty()) {
                return null;
            }
            $games = collect([$pickedGameId => 1]);
        }

        $popular = $this->popularity($games->keys()->all());
        $rank = fn (Package $p) => [
            in_array($p->productKey(), $avoid, true) ? 1 : 0,
            -($mine[$p->productKey()] ?? 0),
            -($popular[$p->productKey()] ?? 0),
            $p->standard_selling_price,
            $p->id,
        ];
        $pools = $eligible->only($games->keys()->all())
            ->map(fn (Collection $packages) => $packages->reject(fn (Package $p) => in_array($p->productKey(), $exclude, true))
                ->sortBy([fn ($a, $b) => $rank($a) <=> $rank($b)])
                ->values());

        // No history: any four of the game's top best sellers, so two newcomers
        // picking the same game don't get the same set.
        if (! $fromHistory) {
            $pools = $pools->map(function (Collection $pool) use ($avoid) {
                [$avoided, $fresh] = $pool->partition(fn (Package $p) => in_array($p->productKey(), $avoid, true));

                return $fresh->take(self::NEWCOMER_POOL)->shuffle()->concat($fresh->slice(self::NEWCOMER_POOL))->concat($avoided)->values();
            });
        }

        $seats = $this->seats($games, $pools->map->count(), $count);
        $dealt = [];

        $topGame = (int) $games->keys()->first();
        $upsize = $allowUpsize ? $this->upsize($listed->get($topGame, collect()), $pools->get($topGame, collect()), $mine, [...$exclude, ...$avoid]) : null;
        if ($upsize !== null && ($seats[$topGame] ?? 0) > 0) {
            $dealt[] = ['package' => $upsize, 'cut_permille' => $this->drawCut($upsize, $terms, $deep), 'is_upsize' => true, 'kind' => 'upsize'];
            $seats[$topGame]--;
        }

        // One "try this" card in the top game: a package the customer never
        // bought, drawn from that game's best sellers, when the game has room
        // for it beside the upsize and the usual pack.
        $taken = $upsize === null ? [] : [$upsize->id];
        if ($fromHistory && ($seats[$topGame] ?? 0) >= 2) {
            $try = $pools[$topGame]
                ->reject(fn (Package $p) => in_array($p->id, $taken, true) || ($mine[$p->productKey()] ?? 0) > 0 || in_array($p->productKey(), $avoid, true))
                ->sortBy([fn ($a, $b) => [-($popular[$a->productKey()] ?? 0), $a->standard_selling_price] <=> [-($popular[$b->productKey()] ?? 0), $b->standard_selling_price]])
                ->take(self::TRY_POOL)
                ->shuffle()
                ->first();

            if ($try !== null) {
                $dealt[] = ['package' => $try, 'cut_permille' => $this->drawCut($try, $terms, $deep), 'is_upsize' => false, 'kind' => 'try'];
                $taken[] = $try->id;
                $seats[$topGame]--;
            }
        }

        foreach ($seats as $gameId => $n) {
            $pool = $pools[$gameId]->reject(fn (Package $p) => in_array($p->id, $taken, true));
            foreach ($pool->take($n) as $package) {
                $dealt[] = ['package' => $package, 'cut_permille' => $this->drawCut($package, $terms, $deep), 'is_upsize' => false, 'kind' => ($mine[$package->productKey()] ?? 0) > 0 ? 'usual' : 'popular'];
            }
        }

        return $dealt;
    }

    /**
     * The games a customer with no history can pick from: sold on this brand,
     * with at least one package a card can be dealt for.
     *
     * @return Collection<int, Game>
     */
    public function pickableGames(Affiliate $brand, NightMarketTerms $terms): Collection
    {
        $eligible = $this->listed($brand, null)
            ->filter(fn (Collection $packages) => $packages->contains(fn (Package $p) => $this->highestQuote($p, $terms, false) !== null));

        return Game::query()->whereKey($eligible->keys())->orderBy('name')->get(['id', 'name', 'slug', 'image_url']);
    }

    /** The cut a card can be dealt at: drawn in 5% steps, from the shallow half without a Delivered order. */
    private function drawCut(Package $package, NightMarketTerms $terms, bool $deep): int
    {
        $max = $this->highestCut($package, $terms, $deep);
        $steps = [];
        for ($cut = $terms->minCutPermille; $cut <= $max; $cut += self::CUT_STEP) {
            if (NightMarketPrice::quote($package->cost_price, $package->standard_selling_price, $cut, (bool) $package->is_combo, $terms) !== null) {
                $steps[] = $cut;
            }
        }

        return $steps === [] ? $max : $steps[random_int(0, count($steps) - 1)];
    }

    private function highestCut(Package $package, NightMarketTerms $terms, bool $deep): int
    {
        $max = $terms->maxCutFor((bool) $package->is_combo);

        return $deep ? $max : intdiv($terms->minCutPermille + $max, 2);
    }

    /** Decision 10: a package is dealt only when it saves the minimum at the highest cut this email can get. */
    private function highestQuote(Package $package, NightMarketTerms $terms, bool $deep): ?NightMarketQuote
    {
        return NightMarketPrice::quote($package->cost_price, $package->standard_selling_price, $this->highestCut($package, $terms, $deep), (bool) $package->is_combo, $terms);
    }

    /**
     * Decision 9: the next package by price above the customer's most-bought
     * one in the game. Null without history there, or when it is already the
     * biggest the card can be dealt for.
     *
     * @param  Collection<int, Package>  $listed
     * @param  Collection<int, Package>  $pool
     * @param  Collection<string, int>  $mine
     * @param  list<string>  $skip
     */
    private function upsize(Collection $listed, Collection $pool, Collection $mine, array $skip): ?Package
    {
        $usual = $listed->filter(fn (Package $p) => ($mine[$p->productKey()] ?? 0) > 0)
            ->sortBy([fn ($a, $b) => [-$mine[$a->productKey()], $a->standard_selling_price] <=> [-$mine[$b->productKey()], $b->standard_selling_price]])
            ->first();

        if ($usual === null) {
            return null;
        }

        return $pool->filter(fn (Package $p) => $p->standard_selling_price > $usual->standard_selling_price && ! in_array($p->productKey(), $skip, true))
            ->sortBy([fn ($a, $b) => [$a->standard_selling_price, $a->id] <=> [$b->standard_selling_price, $b->id]])
            ->first();
    }

    /**
     * Decision 8: one card per game first, then each next card to the game
     * with the highest share per card already given (70/30 gives 3 and 1),
     * never more cards than a game has packages.
     *
     * @param  Collection<int, int>  $share  game id → orders
     * @param  Collection<int, int>  $available  game id → packages
     * @return array<int, int> game id → cards
     */
    private function seats(Collection $share, Collection $available, int $count): array
    {
        $seats = [];
        foreach ($share->keys() as $gameId) {
            if (array_sum($seats) < $count && $available[$gameId] > 0) {
                $seats[$gameId] = 1;
            }
        }

        while (array_sum($seats) < $count) {
            $next = $share->filter(fn (int $n, int $gameId) => isset($seats[$gameId]) && $seats[$gameId] < $available[$gameId])
                ->sortByDesc(fn (int $n, int $gameId) => $n / ($seats[$gameId] + 1))
                ->keys()
                ->first();

            if ($next === null) {
                break;
            }
            $seats[$next]++;
        }

        return $seats;
    }

    /**
     * The package the storefront lists for each product of each game (the
     * catalog's own pick; an owned brand's price is the Standard price).
     *
     * @param  list<int>|null  $gameIds  null: every game
     * @return Collection<int, Collection<int, Package>> game id → listed packages
     */
    private function listed(Affiliate $brand, ?array $gameIds): Collection
    {
        $games = Game::query()
            ->where('is_active', true)
            ->notJoki()
            ->whereNotIn('id', AffiliateGame::hiddenGameIdsFor($brand->id, Region::MY))
            ->when($gameIds !== null, fn (Builder $q) => $q->whereKey($gameIds))
            ->with(['packages' => fn ($q) => $q->where('is_active', true)])
            ->get()
            ->reject(fn (Game $game) => $game->isLoginGame());

        $availability = $this->availability->snapshot($games->flatMap->packages->values());

        return $games->mapWithKeys(fn (Game $game) => [
            $game->id => $game->packages
                ->groupBy(fn (Package $p) => $p->productKey())
                ->map(fn (Collection $group) => $availability->cheapest($group, fn (Package $p) => $p->standard_selling_price))
                ->values(),
        ]);
    }

    /**
     * Best sellers: Delivered orders per product on every owned brand over 90 days.
     *
     * @param  list<int>  $gameIds
     * @return Collection<string, int> product key → orders
     */
    private function popularity(array $gameIds): Collection
    {
        $byPackage = $this->deliveredOnOwnedBrands()
            ->whereIn('game_id', $gameIds)
            ->where('created_at', '>=', now()->subDays(self::HISTORY_DAYS))
            ->selectRaw('package_id, COUNT(*) AS n')
            ->groupBy('package_id')
            ->pluck('n', 'package_id');

        return Package::query()->whereKey($byPackage->keys())->get(['id', 'game_id', 'denomination', 'catalog_code'])
            ->groupBy(fn (Package $p) => $p->productKey())
            ->map(fn (Collection $group) => (int) $group->sum(fn (Package $p) => $byPackage[$p->id]));
    }

    private function delivered(string $email): Builder
    {
        return $this->deliveredOnOwnedBrands()->where('customer_email', $email);
    }

    /** Delivered retail orders on an owned brand: no reseller-wallet order, no test, no joki. */
    private function deliveredOnOwnedBrands(): Builder
    {
        return Order::query()
            ->whereIn('affiliate_id', Affiliate::query()->where('is_owned', true)->select('id'))
            ->whereNull('wallet_reseller_id')
            ->where('is_test', false)
            ->where('delivery_status', DeliveryStatus::Delivered)
            ->notJoki();
    }
}
