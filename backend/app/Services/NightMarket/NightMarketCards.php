<?php

namespace App\Services\NightMarket;

use App\Models\Affiliate;
use App\Models\NightMarketCard;
use App\Models\Package;
use App\Models\PlatformSettings;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * ADR-141 decisions 6, 7, 24 and 28: a verified email's cards for the open
 * week on one brand. Dealt and stored on the first open (NightMarketDealer
 * chooses), shown from then on, rerolled once (every card not bought or
 * being paid for is replaced). The answer is cached in Redis per brand,
 * email and week, and forgotten on a reroll and on every change a checkout
 * makes to a card (NightMarketCardService). Prices are the live formula on
 * the package's current cost (decision 12); checkout prices it again.
 */
final class NightMarketCards
{
    private const CACHE_SECONDS = 120;

    public function __construct(private readonly NightMarketDealer $dealer) {}

    public static function cacheKey(int $brandId, string $email, string $week): string
    {
        return 'night-market:cards:'.$brandId.':'.sha1(Str::lower($email)).':'.$week;
    }

    public static function forget(NightMarketCard $card): void
    {
        Cache::forget(self::cacheKey((int) $card->affiliate_id, $card->email, $card->week_key->format('Y-m-d')));
    }

    /** The email's cards, dealt now if this is the week's first open. A customer with no history is asked to pick a game. */
    public function show(Affiliate $brand, string $email, string $week, PlatformSettings $settings): array
    {
        return Cache::get(self::cacheKey($brand->id, $email, $week))
            ?? $this->locked($brand, $email, $week, fn () => $this->dealIfNone($brand, $email, $week, $settings, null));
    }

    /** No history: deal the picked game's best sellers. A week already dealt answers its cards unchanged. */
    public function dealForGame(Affiliate $brand, string $email, string $week, PlatformSettings $settings, int $gameId): array
    {
        return $this->locked($brand, $email, $week, fn () => $this->dealIfNone($brand, $email, $week, $settings, $gameId));
    }

    /**
     * Decision 6: one free reroll a week. Replaces every card still
     * available; a bought or reserved card stays. Null when the week's
     * reroll is spent, nothing is left to replace, or no full new set can be
     * dealt (the cards and the reroll are then kept).
     */
    public function reroll(Affiliate $brand, string $email, string $week, PlatformSettings $settings): ?array
    {
        return $this->locked($brand, $email, $week, function () use ($brand, $email, $week, $settings) {
            $cards = $this->current($brand, $email, $week);

            if (! $this->canReroll($brand, $email, $week, $cards)) {
                return null;
            }

            $replaced = $cards->where('status', NightMarketCard::STATUS_AVAILABLE);
            $kept = $cards->where('status', '!=', NightMarketCard::STATUS_AVAILABLE);
            $key = fn (NightMarketCard $c) => $c->package->productKey();

            $dealt = $this->dealer->deal(
                $brand,
                $email,
                NightMarketTerms::from($settings),
                count: $replaced->count(),
                exclude: $kept->map($key)->values()->all(),
                avoid: $replaced->map($key)->values()->all(),
                allowUpsize: ! $kept->contains('is_upsize', true),
                // A newcomer's cards are all the game they picked; with history this is ignored.
                pickedGameId: $cards->first()?->game_id,
            ) ?? [];

            if (count($dealt) < $replaced->count()) {
                return null;
            }

            DB::transaction(function () use ($replaced, $dealt, $brand, $email, $week) {
                NightMarketCard::query()->whereKey($replaced->modelKeys())->update(['status' => NightMarketCard::STATUS_REPLACED]);
                // The new cards are revealed by the reroll itself, so they flip again.
                $this->store($brand, $email, $week, $dealt);
            });

            return $this->present($brand, $email, $week, $settings);
        });
    }

    private function dealIfNone(Affiliate $brand, string $email, string $week, PlatformSettings $settings, ?int $gameId): array
    {
        if ($this->current($brand, $email, $week)->isEmpty()) {
            $terms = NightMarketTerms::from($settings);
            $dealt = $this->dealer->deal($brand, $email, $terms, pickedGameId: $gameId);

            if ($dealt === null || $dealt === []) {
                // Never cached: the next open after a pick deals the cards.
                return [
                    'state' => 'pick_game',
                    'week' => $week,
                    'closes_at' => NightMarketWeek::closesAt($week)->toISOString(),
                    'games' => $this->dealer->pickableGames($brand, $terms)
                        ->map(fn ($game) => ['id' => $game->id, 'name' => $game->name, 'slug' => $game->slug, 'image_url' => $game->image_url])
                        ->all(),
                ];
            }

            $this->store($brand, $email, $week, $dealt);
        }

        return $this->present($brand, $email, $week, $settings);
    }

    /**
     * The answer, then the unrevealed cards are marked revealed (decision 24:
     * they flip once). The cached copy already says revealed, so only this
     * answer flips.
     */
    private function present(Affiliate $brand, string $email, string $week, PlatformSettings $settings): array
    {
        $cards = $this->current($brand, $email, $week);
        $terms = NightMarketTerms::from($settings);

        $answer = fn (bool $afterReveal) => [
            'state' => 'cards',
            'week' => $week,
            'closes_at' => NightMarketWeek::closesAt($week)->toISOString(),
            'reroll_available' => $this->canReroll($brand, $email, $week, $cards),
            'cards' => $cards->map(fn (NightMarketCard $card) => $this->cardShape($card, $terms, $afterReveal))->values()->all(),
        ];

        $first = $answer(false);
        NightMarketCard::query()->whereKey($cards->whereNull('revealed_at')->modelKeys())->update(['revealed_at' => now()]);
        Cache::put(self::cacheKey($brand->id, $email, $week), $answer(true), self::CACHE_SECONDS);

        return $first;
    }

    /** The public card: names and customer-facing prices only, never cost or profit. */
    private function cardShape(NightMarketCard $card, NightMarketTerms $terms, bool $afterReveal): array
    {
        $package = $card->package;
        $quote = NightMarketPrice::quote($package->cost_price, $package->standard_selling_price, $card->cut_permille, (bool) $package->is_combo, $terms);
        // A package switched off, or whose margin fell below the minimum saving since it was dealt.
        $buyable = $card->status === NightMarketCard::STATUS_AVAILABLE && $quote !== null && $package->is_active;

        return [
            'id' => $card->id,
            'game' => ['id' => $card->game->id, 'name' => $card->game->name, 'slug' => $card->game->slug, 'image_url' => $card->game->image_url],
            'package' => ['id' => $package->id, 'name' => $package->name],
            'is_upsize' => $card->is_upsize,
            // Decision 22: why it was dealt — upsize, try, usual or popular.
            'kind' => $card->kind ?? ($card->is_upsize ? 'upsize' : 'popular'),
            'status' => $card->status,
            'buyable' => $buyable,
            'normal_price_sen' => $package->standard_selling_price,
            'price_sen' => $quote?->priceSen,
            'saving_sen' => $quote?->savingSen,
            'revealed' => $afterReveal || $card->revealed_at !== null,
        ];
    }

    /** @param  Collection<int, NightMarketCard>  $cards */
    private function canReroll(Affiliate $brand, string $email, string $week, Collection $cards): bool
    {
        return $cards->contains('status', NightMarketCard::STATUS_AVAILABLE)
            && ! $this->weekCards($brand, $email, $week)->where('status', NightMarketCard::STATUS_REPLACED)->exists();
    }

    /** @return Collection<int, NightMarketCard> the week's cards, a reroll's replaced ones left out */
    private function current(Affiliate $brand, string $email, string $week): Collection
    {
        return $this->weekCards($brand, $email, $week)
            ->where('status', '!=', NightMarketCard::STATUS_REPLACED)
            ->with(['package', 'game:id,name,slug,image_url'])
            ->orderBy('id')
            ->get();
    }

    private function weekCards(Affiliate $brand, string $email, string $week)
    {
        return NightMarketCard::query()
            ->where('affiliate_id', $brand->id)
            ->where('email', $email)
            ->whereDate('week_key', $week);
    }

    /** @param  list<array{package: Package, cut_permille: int, is_upsize: bool, kind: string}>  $dealt */
    private function store(Affiliate $brand, string $email, string $week, array $dealt): void
    {
        foreach ($dealt as $deal) {
            NightMarketCard::query()->create([
                'affiliate_id' => $brand->id,
                'email' => $email,
                'week_key' => $week,
                'game_id' => $deal['package']->game_id,
                'package_id' => $deal['package']->id,
                'cut_permille' => $deal['cut_permille'],
                'is_upsize' => $deal['is_upsize'],
                'kind' => $deal['kind'],
            ]);
        }
    }

    /** Two tabs opening at once deal one set: dealing and rerolling run one at a time per brand, email and week. */
    private function locked(Affiliate $brand, string $email, string $week, callable $work): mixed
    {
        return Cache::lock(self::cacheKey($brand->id, $email, $week).':lock', 10)->block(5, $work);
    }
}
