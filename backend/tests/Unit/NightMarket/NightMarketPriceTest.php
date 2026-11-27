<?php

namespace Tests\Unit\NightMarket;

use App\Services\NightMarket\NightMarketPrice;
use App\Services\NightMarket\NightMarketTerms;
use PHPUnit\Framework\TestCase;

/**
 * ADR-141 decision 13: one formula, in sen.
 *   margin = standard − cost
 *   cut    = intdiv(margin × cut‰, 1000)        (rounds in our favour)
 *   floor  = ceil(cost × min_profit_bps / 10000)
 *   price  = cost + max(floor, margin − cut)
 * A combo's cut is capped at its own maximum; a package whose saving is
 * under the minimum is not sold on a card (decision 10).
 */
class NightMarketPriceTest extends TestCase
{
    private function terms(int $minSavingSen = 50): NightMarketTerms
    {
        return new NightMarketTerms(
            minCutPermille: 600,
            maxCutPermille: 900,
            comboMaxCutPermille: 800,
            minProfitBps: 150,
            minSavingSen: $minSavingSen,
        );
    }

    public function test_the_cut_comes_off_the_markup_and_rounds_in_our_favour(): void
    {
        // 86 Diamonds-like: cost RM20.00, standard RM23.00, margin 300 sen, 75% cut.
        $quote = NightMarketPrice::quote(2000, 2300, 750, false, $this->terms());

        $this->assertNotNull($quote);
        // cut = intdiv(300 × 750, 1000) = 225; price = 2000 + 75 = 2075.
        $this->assertSame(2075, $quote->priceSen);
        $this->assertSame(225, $quote->savingSen);
        $this->assertSame(750, $quote->cutPermille);
        $this->assertFalse($quote->floorApplied);

        // 301 sen × 750‰ = 225.75 → 225 off, never 226.
        $this->assertSame(2076, NightMarketPrice::quote(2000, 2301, 750, false, $this->terms())->priceSen);
    }

    public function test_the_profit_floor_wins_when_the_cut_would_go_below_it(): void
    {
        // cost RM100, margin RM2.00, 90% cut would leave RM0.20; floor = ceil(10000 × 1.5%) = 150.
        $quote = NightMarketPrice::quote(10000, 10200, 900, false, $this->terms());

        $this->assertSame(10150, $quote->priceSen);
        $this->assertSame(50, $quote->savingSen);
        $this->assertTrue($quote->floorApplied);
    }

    public function test_the_floor_rounds_up(): void
    {
        // floor = ceil(1001 × 150 / 10000) = ceil(15.015) = 16.
        $quote = NightMarketPrice::quote(1001, 2001, 900, false, $this->terms(minSavingSen: 1));

        $this->assertSame(1001 + 100, $quote->priceSen); // margin 1000 − cut 900 = 100 > floor 16
        $this->assertSame(1001 + 16, NightMarketPrice::quote(1001, 1101, 900, false, $this->terms(minSavingSen: 1))->priceSen);
    }

    public function test_a_combo_cut_is_capped_at_the_combo_maximum(): void
    {
        $quote = NightMarketPrice::quote(8000, 9000, 900, true, $this->terms());

        $this->assertSame(800, $quote->cutPermille);
        $this->assertSame(8200, $quote->priceSen); // cut = 800 of 1000
    }

    public function test_a_cut_outside_the_range_is_clamped(): void
    {
        $this->assertSame(900, NightMarketPrice::quote(2000, 3000, 999, false, $this->terms())->cutPermille);
        $this->assertSame(600, NightMarketPrice::quote(2000, 3000, 100, false, $this->terms())->cutPermille);
    }

    public function test_a_saving_under_the_minimum_is_not_offered(): void
    {
        // margin 40 sen: even a 90% cut saves 36 sen < RM0.50.
        $this->assertNull(NightMarketPrice::quote(2000, 2040, 900, false, $this->terms()));
        // No margin at all, or a price under cost: nothing to cut.
        $this->assertNull(NightMarketPrice::quote(2000, 2000, 900, false, $this->terms(minSavingSen: 0)));
        $this->assertNull(NightMarketPrice::quote(2000, 1900, 900, false, $this->terms(minSavingSen: 0)));
    }

    public function test_the_price_is_never_below_cost_plus_floor_nor_above_standard(): void
    {
        $terms = $this->terms(minSavingSen: 0);

        foreach ([1, 99, 100, 1001, 2000, 4217, 33333, 100000, 999999] as $cost) {
            foreach ([0, 1, 7, 15, 150, 333, 1000, 25000] as $margin) {
                foreach ([0, 600, 650, 750, 800, 900, 1000] as $cut) {
                    foreach ([false, true] as $combo) {
                        $quote = NightMarketPrice::quote($cost, $cost + $margin, $cut, $combo, $terms);

                        if ($quote === null) {
                            continue;
                        }

                        $floor = intdiv($cost * 150 + 9999, 10000);
                        $this->assertGreaterThanOrEqual($cost + $floor, $quote->priceSen, "cost {$cost} margin {$margin} cut {$cut}");
                        $this->assertLessThan($cost + $margin, $quote->priceSen, "a card always saves something: cost {$cost} margin {$margin}");
                        $this->assertSame($cost + $margin - $quote->priceSen, $quote->savingSen);
                    }
                }
            }
        }
    }
}
