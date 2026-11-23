<?php

namespace App\Services\Supplier\Digiflazz\Seller;

use Carbon\CarbonInterface;

/**
 * ADR-146: which seller each SKU of one denomination should hold. A group is
 * a `_PG1`/`_PG2` pair or a single SKU. Pure, so the founder's rules are
 * pinned by unit tests rather than by a live panel.
 *
 * The two cheapest available sellers with distinct names are the targets
 * (decision 6). A code already holding a target keeps it; the others take
 * what is left, PG1 first. That gives the founder's script's result when
 * neither or both codes already hold a target, and moves only the one code
 * that needs it otherwise (2026-11-23 addendum), so no code rises while its
 * own seller still serves (decision 4).
 */
final class SellerChoice
{
    public const AUTO = 'auto';

    public const TRUSTED = 'trusted';

    public const MANUAL = 'manual';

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

        usort($group, fn (SkuState $a, SkuState $b) => strcmp($a->sku, $b->sku));

        $decisions = [];
        $movable = [];
        $held = [];

        foreach ($group as $state) {
            $pinned = in_array($state->sku, $this->pinnedSkus, true);

            if ($state->ours && ! $pinned) {
                $movable[] = $state;

                continue;
            }

            // The panel refuses a seller its pair already holds.
            $held[] = $state->currentSeller;

            if ($state->ours && ! $this->serves($state)) {
                $decisions[] = new SellerDecision($state->sku, SellerDecision::SKIP, 'pinned_unavailable', $state->currentSeller, $this->currentPrice($state));
            }
        }

        if ($movable === []) {
            return $decisions;
        }

        $targets = array_slice(array_map(fn (SellerOffer $o) => $o->seller, $this->candidates($movable[0], $held)), 0, count($movable));

        $rest = [];
        foreach ($movable as $state) {
            if (in_array($state->currentSeller, $targets, true) && $this->serves($state) && $this->trusts($state->currentSeller)) {
                $targets = array_values(array_diff($targets, [$state->currentSeller]));
            } else {
                $rest[] = $state;
            }
        }

        foreach ($rest as $i => $state) {
            $decision = $this->move($state, $targets[$i] ?? null, $held);

            if ($decision !== null) {
                $decisions[] = $decision;
            }
        }

        return $decisions;
    }

    private function move(SkuState $state, ?string $target, array $held): ?SellerDecision
    {
        $from = $this->currentPrice($state);
        $serves = $this->serves($state);
        $trusted = $this->trusts($state->currentSeller);
        $skip = fn (string $reason, ?SellerOffer $to = null) => new SellerDecision($state->sku, SellerDecision::SKIP, $reason, $state->currentSeller, $from, $to?->seller, $to?->priceIdr);

        if ($target === null) {
            return match (true) {
                $serves && $trusted => null,
                $this->policy === self::TRUSTED => $skip('no_trusted_available'),
                default => $skip('no_seller_available'),
            };
        }

        $to = collect($this->candidates($state, $held))->first(fn (SellerOffer $o) => $o->seller === $target);

        if ($to === null) {
            return $skip('not_offered');
        }

        if ($serves && $trusted) {
            return $to->priceIdr < $from
                ? new SellerDecision($state->sku, SellerDecision::SWITCH, 'cheaper', $state->currentSeller, $from, $to->seller, $to->priceIdr)
                : null;
        }

        // Decisions 4 and 22: a rise only to replace a seller that can't serve, and never past the cap.
        if ($to->priceIdr * 100 > $from * (100 + $this->riseCapPct)) {
            return $skip('rise_cap', $to);
        }

        return new SellerDecision($state->sku, SellerDecision::SWITCH, $serves ? 'current_untrusted' : 'current_unavailable', $state->currentSeller, $from, $to->seller, $to->priceIdr);
    }

    /** @return list<SellerOffer> available, allowed and not held by the pair, cheapest first */
    private function candidates(SkuState $state, array $held): array
    {
        $offers = array_values(array_filter($state->offers, fn (SellerOffer $o) => $o->unavailableReason($this->at, $this->cutoffBufferMinutes) === null
            && ! in_array($o->seller, $held, true)
            && $this->trusts($o->seller)));

        usort($offers, fn (SellerOffer $a, SellerOffer $b) => [$a->priceIdr, $a->seller] <=> [$b->priceIdr, $b->seller]);

        return $offers;
    }

    private function serves(SkuState $state): bool
    {
        $offer = $state->offer($state->currentSeller);

        return $offer !== null && $offer->unavailableReason($this->at, $this->cutoffBufferMinutes) === null;
    }

    private function trusts(string $seller): bool
    {
        return $this->policy !== self::TRUSTED || in_array($seller, $this->trusted, true);
    }

    private function currentPrice(SkuState $state): int
    {
        return $state->offer($state->currentSeller)?->priceIdr ?? $state->currentPriceIdr;
    }
}
