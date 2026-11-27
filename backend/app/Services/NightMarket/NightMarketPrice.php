<?php

namespace App\Services\NightMarket;

/**
 * ADR-141 decision 13: the one Night Market price formula, in sen, pure.
 *
 *   margin = standard − cost        (the stored figures, which already cover
 *                                    combo pricing and `combo_override_price`)
 *   cut    = intdiv(margin × cut‰, 1000)          rounds in our favour
 *   floor  = ceil(cost × min_profit_bps / 10000)  never sell at cost
 *   price  = cost + max(floor, margin − cut)
 *
 * The cut is clamped to the panel's range, and a combo's to its own lower
 * maximum. Returns null when the card would save less than the panel's
 * minimum (decision 10), including when there is no margin to cut.
 * `price < cost + margin` always holds for a non-null quote, and so does
 * `price ≥ cost + floor` (NightMarketPriceTest).
 */
final class NightMarketPrice
{
    public static function quote(int $costSen, int $standardSen, int $cutPermille, bool $isCombo, NightMarketTerms $terms): ?NightMarketQuote
    {
        $margin = $standardSen - $costSen;

        if ($costSen <= 0 || $margin <= 0) {
            return null;
        }

        $cutPermille = max($terms->minCutPermille, min($cutPermille, $terms->maxCutFor($isCombo)));
        $cut = intdiv($margin * $cutPermille, 1000);
        $floor = intdiv($costSen * $terms->minProfitBps + 9999, 10000);
        $profit = max($floor, $margin - $cut);
        $price = $costSen + $profit;
        $saving = $standardSen - $price;

        if ($saving <= 0 || $saving < $terms->minSavingSen) {
            return null;
        }

        return new NightMarketQuote(
            priceSen: $price,
            savingSen: $saving,
            cutPermille: $cutPermille,
            floorApplied: $floor > $margin - $cut,
        );
    }
}
