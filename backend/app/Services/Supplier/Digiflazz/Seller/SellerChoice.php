<?php

namespace App\Services\Supplier\Digiflazz\Seller;

use Carbon\CarbonInterface;

/**
 * ADR-146: which seller each SKU of one denomination should hold. A group is
 * the codes of one panel product (a PG1/PG2 pair) or a single SKU. Pure, so the founder's rules are
 * pinned by unit tests rather than by a live panel.
 *
 * PG1 takes the cheapest available seller and PG2 the cheapest of the rest,
 * by name (decision 6, item 14 of the 2026-11-23 addendum): every combo is
 * built from one PG family, so PG1's combos are the cheapest only when every
 * PG1 code is. A seller tied on price with the best stays put.
 */
final class SellerChoice
{
    public const AUTO = 'auto';

    public const TRUSTED = 'trusted';

    public const MANUAL = 'manual';

    /**
     * A game with no policy row, and a code with no game (2027-01-01
     * addendum): every code on in the panel is optimized unless the founder
     * sets its game otherwise. Every reader of a game's policy goes through
     * `policyFor()`.
     */
    public const DEFAULT_POLICY = self::AUTO;

    public static function policyFor(?string $stored): string
    {
        return $stored ?? self::DEFAULT_POLICY;
    }

    /** Whether a Live run saves this game's switches: Manual, and a Trusted list with no seller, never do. */
    public static function saves(string $policy, array $trusted): bool
    {
        return $policy === self::AUTO || ($policy === self::TRUSTED && $trusted !== []);
    }

    /**
     * @param  list<string>  $trusted  seller names, for a TRUSTED game
     * @param  list<string>  $pinnedSkus  decision 15
     */
    public function __construct(
        private readonly string $policy,
        private readonly array $trusted,
        private readonly array $pinnedSkus,
        private readonly float $riseCapPct,
        private readonly CarbonInterface $at,
        private readonly int $cutoffBufferMinutes,
    ) {}

    /**
     * @param  list<SkuState>  $group
     * @return list<SellerDecision> only the SKUs that switch or are reported
     */
    public function decide(array $group): array
    {
        if ($this->policy === self::MANUAL || ($this->policy === self::TRUSTED && $this->trusted === [])) {
            return [];
        }

        // A code we sell first, so one we don't never takes the cheapest seller from it (2027-01-01 addendum);
        // then PG1 first by its suffix; the rest of the code can differ within a pair.
        usort($group, fn (SkuState $a, SkuState $b) => [! $a->sold, self::pgNumber($a->sku), $a->sku] <=> [! $b->sold, self::pgNumber($b->sku), $b->sku]);

        $decisions = [];
        $movable = [];
        $held = [];

        foreach ($group as $state) {
            $pinned = in_array($state->sku, $this->pinnedSkus, true);

            if ($state->enabled && ! $pinned) {
                $movable[] = $state;

                continue;
            }

            // The panel refuses a seller its pair already holds.
            $held[] = $state->currentSeller;

            if ($state->enabled && ! $this->serves($state)) {
                $decisions[] = new SellerDecision($state->sku, SellerDecision::SKIP, 'pinned_unavailable', $state->currentSeller, $this->currentPrice($state));
            }
        }

        if ($movable === []) {
            return $decisions;
        }

        $assigned = $this->assign($movable, $held);

        // A later code with nowhere to go still holds the seller an earlier code would take, and
        // the panel refuses one seller on two codes: that later code keeps its seller (it is held).
        if (is_string($assigned)) {
            $stuck = collect($movable)->firstWhere('sku', $assigned);
            $movable = array_values(array_filter($movable, fn (SkuState $s) => $s !== $stuck));
            $assigned = $this->assign($movable, [...$held, $stuck->currentSeller]);
        }

        return [...$decisions, ...$this->guardSwap($movable, $held, $assigned)];
    }

    /**
     * An inverted pair is a cycle: PG1 wants PG2's seller and PG2 wants PG1's. The panel refuses
     * one seller on both codes, so a swap is saved as PG2 → a third seller, PG1 → its new seller,
     * PG2 → its new seller (Phase 2). With no third seller PG2 can stand on, it can't be done:
     * the pair stays as it is and PG1 is reported.
     *
     * @param  list<SkuState>  $movable
     * @param  list<SellerDecision>  $decisions
     * @return list<SellerDecision>
     */
    private function guardSwap(array $movable, array $held, array $decisions): array
    {
        $switches = collect($decisions)->where('action', SellerDecision::SWITCH)->keyBy('sku');

        foreach ($switches as $first) {
            $second = $switches->first(fn (SellerDecision $d) => $d !== $first && $d->fromSeller === $first->toSeller && $d->toSeller === $first->fromSeller);
            $secondState = $second === null ? null : collect($movable)->firstWhere('sku', $second->sku);

            if ($secondState === null || $this->candidates($secondState, [...$held, $first->fromSeller, $first->toSeller]) !== []) {
                continue;
            }

            $kept = array_values(array_filter($decisions, fn (SellerDecision $d) => $d !== $first && $d !== $second));
            $kept[] = new SellerDecision($first->sku, SellerDecision::SKIP, 'swap_needs_third_seller', $first->fromSeller, $first->fromPriceIdr, $first->toSeller, $first->toPriceIdr);

            return $kept;
        }

        return $decisions;
    }

    /**
     * ADR-146 2026-11-23 addendum item 14 (founder): PG1 takes the cheapest seller, PG2 the
     * cheapest left, because every combo is built from one PG family; a seller tied on price
     * with the best stays. Returns the SKU of a code left with no seller while an earlier code
     * would take the one it holds.
     *
     * @param  list<SkuState>  $movable  in PG order
     * @return list<SellerDecision>|string
     */
    private function assign(array $movable, array $held): array|string
    {
        $decisions = [];
        $taken = $held;
        $takenFrom = [];

        foreach ($movable as $state) {
            $best = $this->candidates($state, $taken)[0] ?? null;
            $serves = $this->serves($state) && $this->trusts($state->currentSeller);
            $free = ! in_array($state->currentSeller, $taken, true);

            if ($serves && $free && ($best === null || $this->currentPrice($state) <= $best->priceIdr)) {
                $taken[] = $state->currentSeller;

                continue;
            }

            if ($best === null) {
                if ($serves && isset($takenFrom[$state->currentSeller])) {
                    return $state->sku;
                }

                $decision = $this->move($state, null, $free);
            } else {
                $taken[] = $best->seller;
                $takenFrom[$best->seller] = true;
                $decision = $this->move($state, $best, $free);
            }

            if ($decision !== null) {
                $decisions[] = $decision;
            }
        }

        return $decisions;
    }

    private static function pgNumber(string $sku): int
    {
        return preg_match('/_PG(\d+)$/', $sku, $m) ? (int) $m[1] : 0;
    }

    /** @param  bool  $free  false when an earlier code of the pair takes this code's seller */
    private function move(SkuState $state, ?SellerOffer $to, bool $free): ?SellerDecision
    {
        $from = $this->currentPrice($state);
        $serves = $this->serves($state);
        $trusted = $this->trusts($state->currentSeller);
        $skip = fn (string $reason, ?SellerOffer $to = null) => new SellerDecision($state->sku, SellerDecision::SKIP, $reason, $state->currentSeller, $from, $to?->seller, $to?->priceIdr);
        $switch = fn (string $reason) => new SellerDecision($state->sku, SellerDecision::SWITCH, $reason, $state->currentSeller, $from, $to->seller, $to->priceIdr, $to->skuId);

        if ($to === null) {
            return $this->policy === self::TRUSTED ? $skip('no_trusted_available') : $skip('no_seller_available');
        }

        if ($serves && $trusted) {
            // PG1 took this code's seller: it takes the next cheapest, even dearer (item 14).
            return $free ? $switch('cheaper') : $switch('pair_order');
        }

        // ADR-146 2026-12-18 addendum: a SKU whose seller is gone and has no last price can't measure a rise.
        if ($from <= 0) {
            return $skip('no_reference_price', $to);
        }

        // Decisions 4 and 22: a rise to replace a seller that can't serve, never past the cap.
        if ($to->priceIdr * 100 > $from * (100 + $this->riseCapPct)) {
            return $skip('rise_cap', $to);
        }

        return $switch($serves ? 'current_untrusted' : 'current_unavailable');
    }

    /**
     * @return list<SellerOffer> one per seller, its cheapest seller SKU that can serve; allowed
     *                           and not held by the pair; cheapest first
     */
    private function candidates(SkuState $state, array $held): array
    {
        $offers = array_values(array_filter($state->offers, fn (SellerOffer $o) => $o->unavailableReason($this->at, $this->cutoffBufferMinutes) === null
            && ! in_array($o->seller, $held, true)
            && $this->trusts($o->seller)));

        usort($offers, fn (SellerOffer $a, SellerOffer $b) => [$a->priceIdr, $a->seller, $a->skuId] <=> [$b->priceIdr, $b->seller, $b->skuId]);

        $bySeller = [];
        foreach ($offers as $offer) {
            $bySeller[$offer->seller] ??= $offer;
        }

        return array_values($bySeller);
    }

    private function serves(SkuState $state): bool
    {
        $offer = $state->currentOffer();

        return $offer !== null && $offer->unavailableReason($this->at, $this->cutoffBufferMinutes) === null;
    }

    private function trusts(string $seller): bool
    {
        return $this->policy !== self::TRUSTED || in_array($seller, $this->trusted, true);
    }

    private function currentPrice(SkuState $state): int
    {
        return $state->currentOffer()?->priceIdr ?? $state->currentPriceIdr;
    }
}
