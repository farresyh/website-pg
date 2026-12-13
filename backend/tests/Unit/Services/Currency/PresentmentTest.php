<?php

namespace Tests\Unit\Services\Currency;

use App\Services\Currency\Presentment;
use App\Services\Region\Region;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use PHPUnit\Framework\TestCase;

/**
 * ADR-154 2026-12-13 quote addendum, decisions 3 and 11: the selling price in
 * the customer's currency, from HitPay's own rate, never settles below the
 * MYR price it came from.
 */
class PresentmentTest extends TestCase
{
    public function test_the_worked_examples_of_the_addendum(): void
    {
        $this->assertSame(316, Presentment::convert(1000, Region::SG, '0.3107596386', 50));   // S$3.16
        $this->assertSame(15600, Presentment::convert(1000, Region::PH, '15.3486689053', 50)); // ₱156
    }

    public function test_php_rounds_up_to_a_whole_peso_and_sgd_to_a_cent(): void
    {
        // RM1.00 at 15.0 PHP with no buffer: 15 × 1.01 = 15.15 → ₱16.
        $this->assertSame(1600, Presentment::convert(100, Region::PH, '15', 0));
        // RM1.00 at 0.3 SGD: 0.303 → S$0.31.
        $this->assertSame(31, Presentment::convert(100, Region::SG, '0.3', 0));
    }

    public function test_an_exact_step_is_not_rounded_up_again(): void
    {
        // RM100.00 × 0.99 × 1.01 = 99.99 exactly: no float ceil can turn it into 100.00.
        $this->assertSame(9999, Presentment::convert(10000, Region::SG, '0.99', 0));
    }

    public function test_malaysia_is_not_converted(): void
    {
        $this->assertSame(1234, Presentment::convert(1234, Region::MY, '1', 50));
    }

    public function test_every_price_settles_at_or_above_its_myr_price(): void
    {
        mt_srand(154);
        $rates = [[Region::SG, ['0.2900000000', '0.3107596386', '0.3333333333']], [Region::PH, ['12.5', '15.3486689053', '17.9999999999']]];

        foreach ($rates as [$region, $list]) {
            foreach ($list as $rate) {
                foreach ([0, 50, 200] as $bufferBps) {
                    for ($i = 0; $i < 300; $i++) {
                        $myrSen = mt_rand(1, 5_000_000);
                        $localMinor = Presentment::convert($myrSen, $region, $rate, $bufferBps);

                        // HitPay settles local ÷ rate ÷ 1.01, in MYR (ADR-154 2026-12-13 Context).
                        $settledSen = BigDecimal::of($localMinor)->dividedBy($rate, 20, RoundingMode::Down)
                            ->dividedBy('1.01', 20, RoundingMode::Down);

                        $this->assertTrue(
                            $settledSen->isGreaterThanOrEqualTo($myrSen),
                            "{$region->value} {$rate} +{$bufferBps}bps: RM{$myrSen} sen → {$localMinor} settles {$settledSen}",
                        );
                    }
                }
            }
        }
    }
}
