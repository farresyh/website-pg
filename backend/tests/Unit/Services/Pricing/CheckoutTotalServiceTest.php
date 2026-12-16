<?php

namespace Tests\Unit\Services\Pricing;

use App\Services\Pricing\CheckoutTotal;
use App\Services\Pricing\CheckoutTotalService;
use App\Services\Pricing\FeeRounding;
use App\Services\Pricing\InvalidPricingConfigException;
use App\Services\Pricing\PaymentAmountOutsideLimitsException;
use App\Services\Pricing\PaymentMethodFeeConfig;
use PHPUnit\Framework\TestCase;

class CheckoutTotalServiceTest extends TestCase
{
    /**
     * Worked example using Xendit's real published Malaysia rate for
     * Domestic Debit cards (1.90% + MYR 0.90) confirmed via xendit.co/en-my/pricing.
     * selling_price RM50.00, voucher RM10.00 => fee_base RM40.00.
     * transaction_fee = round(4000 * 1.9%) + 90 = 76 + 90 = 166 (RM1.66).
     * final_amount = 4000 + 166 = 4166 (RM41.66).
     */
    public function test_calculates_final_amount_with_voucher_discount_applied_before_fee(): void
    {
        $service = new CheckoutTotalService;
        $cardFee = new PaymentMethodFeeConfig(percentageRate: 1.9, flatFeeMinor: 90);

        $total = $service->calculate(
            sellingPrice: 5000,
            voucherDiscount: 1000,
            fee: $cardFee,
        );

        $this->assertSame(5000, $total->sellingPrice);
        $this->assertSame(1000, $total->voucherDiscount);
        $this->assertSame(4000, $total->feeBase);
        $this->assertSame(169, $total->transactionFee);   // CHIP's 1.9% + RM0.90 of the RM41.69 paid
        $this->assertSame(4169, $total->finalAmount);
    }

    /**
     * No voucher (the common case) — fee_base equals selling_price.
     * transaction_fee = round(5000 * 1.9%) + 90 = 95 + 90 = 185.
     */
    public function test_calculates_final_amount_with_no_voucher(): void
    {
        $service = new CheckoutTotalService;
        $cardFee = new PaymentMethodFeeConfig(percentageRate: 1.9, flatFeeMinor: 90);

        $total = $service->calculate(
            sellingPrice: 5000,
            voucherDiscount: 0,
            fee: $cardFee,
        );

        $this->assertSame(5000, $total->feeBase);
        $this->assertSame(189, $total->transactionFee);
        $this->assertSame(5189, $total->finalAmount);
    }

    /**
     * FPX/DuitNow-style fee: flat-only (percentageRate = 0), matching
     * Xendit's real published rate — MYR 1.20 + MYR 0.90 processing = 210 sen.
     */
    public function test_calculates_flat_only_fee_for_fpx_style_payment_method(): void
    {
        $service = new CheckoutTotalService;
        $fpxFee = new PaymentMethodFeeConfig(percentageRate: 0.0, flatFeeMinor: 210);

        $total = $service->calculate(
            sellingPrice: 5000,
            voucherDiscount: 0,
            fee: $fpxFee,
        );

        $this->assertSame(210, $total->transactionFee);
        $this->assertSame(5210, $total->finalAmount);
    }

    /**
     * Business invariant: a voucher can never discount more than the
     * selling price itself — this would make fee_base negative, which is
     * nonsensical (never a valid state, always a bug or tampered request).
     */
    public function test_rejects_voucher_discount_exceeding_selling_price(): void
    {
        $service = new CheckoutTotalService;
        $cardFee = new PaymentMethodFeeConfig(percentageRate: 1.9, flatFeeMinor: 90);

        $this->expectException(InvalidPricingConfigException::class);

        $service->calculate(
            sellingPrice: 5000,
            voucherDiscount: 6000,
            fee: $cardFee,
        );
    }

    /**
     * A negative voucher discount would inflate fee_base/final_amount
     * above the actual selling price instead of reducing it — reject
     * outright rather than silently overcharge.
     */
    public function test_rejects_negative_voucher_discount(): void
    {
        $service = new CheckoutTotalService;
        $cardFee = new PaymentMethodFeeConfig(percentageRate: 1.9, flatFeeMinor: 90);

        $this->expectException(InvalidPricingConfigException::class);

        $service->calculate(
            sellingPrice: 5000,
            voucherDiscount: -1,
            fee: $cardFee,
        );
    }

    /**
     * Rounding policy: fractional sen round half away from zero — a
     * deliberate financial policy, not an accident of PHP's round()
     * default. 2.5% of the RM1.03 paid is 2.575, so 3.
     */
    public function test_rounds_fractional_sen_half_away_from_zero(): void
    {
        $service = new CheckoutTotalService;
        $fee = new PaymentMethodFeeConfig(percentageRate: 2.5, flatFeeMinor: 0);

        $total = $service->calculate(
            sellingPrice: 100,
            voucherDiscount: 0,
            fee: $fee,
        );

        $this->assertSame(3, $total->transactionFee);
    }

    /**
     * CHIP takes its percentage of what the customer pays, fee included, so
     * the fee is grossed up. Production DuitNow settlements (1%, 2026-10):
     * RM40.19 paid RM40.59 and CHIP took 41 sen where we had charged 40;
     * RM25.45 → 26 not 25; RM40.74 → 41 either way.
     */
    public function test_a_percentage_fee_is_chips_cut_of_what_the_customer_pays(): void
    {
        $duitNow = new PaymentMethodFeeConfig(percentageRate: 1.0, flatFeeMinor: 0);
        $fee = fn (int $base) => (new CheckoutTotalService)->calculate(sellingPrice: $base, voucherDiscount: 0, fee: $duitNow)->transactionFee;

        $this->assertSame([41, 26, 41, 4, 20], [$fee(4019), $fee(2545), $fee(4074), $fee(413), $fee(1990)]);
    }

    public function test_a_rate_of_100_percent_or_more_is_refused(): void
    {
        $this->expectException(InvalidPricingConfigException::class);

        (new CheckoutTotalService)->calculate(sellingPrice: 100, voucherDiscount: 0, fee: new PaymentMethodFeeConfig(percentageRate: 100.0, flatFeeMinor: 0));
    }

    /**
     * Each gateway rounds its own cut differently (prod, read-only, 2026-12-11):
     * CHIP half up (840 of 840 DuitNow orders), HitPay down (130 of 130 Touch
     * 'n Go), Curlec up (4 of 4). The surcharge must equal the gateway's cut of
     * what the customer pays. Curlec took 131 sen of RM86.98 where we charged 130.
     */
    public function test_the_surcharge_follows_the_gateways_own_rounding(): void
    {
        $fee = fn (int $base, float $rate, FeeRounding $r) => (new CheckoutTotalService)
            ->calculate(sellingPrice: $base, voucherDiscount: 0, fee: new PaymentMethodFeeConfig(percentageRate: $rate, flatFeeMinor: 0, rounding: $r))
            ->transactionFee;

        // Curlec, real orders: 85.68 -> 131 (Curlec's fee), 4.80 -> 8, 42.83 -> 66, 39.95 -> 61.
        $this->assertSame([131, 8, 66, 61], [$fee(8568, 1.5, FeeRounding::Up), $fee(480, 1.5, FeeRounding::Up), $fee(4283, 1.5, FeeRounding::Up), $fee(3995, 1.5, FeeRounding::Up)]);
        // HitPay, real orders where we charged a sen over its cut: 7.58 -> 14 (we charged 15), 20.95 -> 40 (41), 41.79 -> 80 (81).
        $this->assertSame([14, 40, 80], [$fee(758, 1.9, FeeRounding::Down), $fee(2095, 1.9, FeeRounding::Down), $fee(4179, 1.9, FeeRounding::Down)]);
        // CHIP keeps half up: unchanged.
        $this->assertSame([41, 26, 41, 4, 20], [$fee(4019, 1.0, FeeRounding::HalfUp), $fee(2545, 1.0, FeeRounding::HalfUp), $fee(4074, 1.0, FeeRounding::HalfUp), $fee(413, 1.0, FeeRounding::HalfUp), $fee(1990, 1.0, FeeRounding::HalfUp)]);
    }

    /** The invariant, on every base up to RM300 and each live rate: surcharge == the gateway's cut of the total. */
    public function test_the_surcharge_always_equals_the_gateways_cut_of_the_total(): void
    {
        $service = new CheckoutTotalService;
        foreach ([FeeRounding::HalfUp, FeeRounding::Up, FeeRounding::Down] as $rounding) {
            foreach ([[1.0, 0], [1.5, 0], [1.9, 0], [2.0, 0], [6.5, 0], [1.2, 100]] as [$rate, $flat]) {
                $config = new PaymentMethodFeeConfig(percentageRate: $rate, flatFeeMinor: $flat, rounding: $rounding);
                for ($base = 1; $base <= 30000; $base += 7) {
                    $total = $service->calculate(sellingPrice: $base, voucherDiscount: 0, fee: $config);
                    $cut = $rounding->of($total->finalAmount * (int) round($rate * 100), 10000) + $flat;
                    if ($cut !== $total->transactionFee) {
                        $this->fail("{$rounding->name} {$rate}%+{$flat} base {$base}: charged {$total->transactionFee}, gateway takes {$cut}");
                    }
                }
            }
        }
        $this->addToAssertionCount(1);
    }

    /** ADR-022 2026-12-11 PayLater addendum, decisions 7–8: the limit is on the fee base; 0 (a full voucher cover) always passes. */
    public function test_a_methods_minimum_is_checked_on_the_fee_base(): void
    {
        $payLater = new PaymentMethodFeeConfig(percentageRate: 6.5, flatFeeMinor: 0, rounding: FeeRounding::Down, minOrderMinor: 2000);
        $service = new CheckoutTotalService;

        $this->assertSame(2000, $service->calculate(sellingPrice: 2500, voucherDiscount: 500, fee: $payLater)->feeBase);
        $this->assertSame(0, $service->calculate(sellingPrice: 2500, voucherDiscount: 2500, fee: $payLater)->feeBase);
        $this->assertTrue($payLater->allowsAmount(0));
        $this->assertFalse($payLater->allowsAmount(1999));

        $this->expectException(PaymentAmountOutsideLimitsException::class);
        $service->calculate(sellingPrice: 2500, voucherDiscount: 501, fee: $payLater);
    }

    /** ADR-154 2026-12-14 addendum, decision 4: PayNow on HitPay (rounds down), 0.9% (min S$0.20) below S$100, 0.65% + S$0.30 from it. */
    private function payNow(): PaymentMethodFeeConfig
    {
        return new PaymentMethodFeeConfig(percentageRate: 0.9, flatFeeMinor: 0, rounding: FeeRounding::Down, minOrderMinor: 50,
            minFeeMinor: 20, maxOrderMinor: 500000, bands: [['from_minor' => 10000, 'percentage_rate' => 0.65, 'flat_fee_minor' => 30]], currency: 'SGD');
    }

    public function test_paynow_fee_takes_the_band_its_own_charged_total_falls_in(): void
    {
        $service = new CheckoutTotalService;

        $this->assertSame([81, 9081], $this->feeAndTotal($service->calculate(9000, 0, $this->payNow())));     // 0.9% of S$90.81
        $this->assertSame([20, 1020], $this->feeAndTotal($service->calculate(1000, 0, $this->payNow())));     // the S$0.20 minimum
        // S$99.50 crosses S$100 once its fee is added, so it pays the upper band: 0.65% of S$100.45 + S$0.30.
        $this->assertSame([95, 10045], $this->feeAndTotal($service->calculate(9950, 0, $this->payNow())));
        $this->assertSame([95, 10095], $this->feeAndTotal($service->calculate(10000, 0, $this->payNow())));
    }

    /**
     * PR 7-prep A4: just below a band, two fees can both equal the gateway's
     * cut. S$99.10 pays S$0.89 (total S$99.99, lower band), never S$0.95
     * (total S$100.05, upper band): the customer pays the lowest fee that
     * still covers the cut, and we still receive the whole base.
     */
    public function test_the_fee_is_the_lowest_one_that_covers_the_gateways_cut(): void
    {
        $this->assertSame([89, 9999], $this->feeAndTotal((new CheckoutTotalService)->calculate(9910, 0, $this->payNow())));
    }

    /** The fee is always the least fixed point, for every method shape: brute force agrees. */
    public function test_the_fee_is_always_the_least_fee_equal_to_the_cut(): void
    {
        $configs = [
            new PaymentMethodFeeConfig(1.5, 0),                                          // CHIP-style, half up
            new PaymentMethodFeeConfig(1.0, 100, FeeRounding::Up),                       // percentage + flat, Curlec rounding
            new PaymentMethodFeeConfig(1.5, 0, FeeRounding::Down, minFeeMinor: 30),      // HitPay with a minimum
            $this->payNow(),
        ];
        mt_srand(154);
        $service = new CheckoutTotalService;

        foreach ($configs as $fee) {
            for ($i = 0; $i < 400; $i++) {
                $base = mt_rand(50, 300000);
                $least = 0;
                while ($fee->cutOf($base + $least) !== $least) {
                    $least++;
                }
                $this->assertSame($least, $service->calculate($base, 0, $fee)->transactionFee, "base {$base}");
            }
        }
    }

    public function test_qrph_fee_is_one_percent_or_twenty_pesos_whichever_is_higher(): void
    {
        $qrPh = new PaymentMethodFeeConfig(percentageRate: 1.0, flatFeeMinor: 0, rounding: FeeRounding::Down, minOrderMinor: 2000,
            minFeeMinor: 2000, maxOrderMinor: 6500000, currency: 'PHP');
        $service = new CheckoutTotalService;

        $this->assertSame([2000, 17300], $this->feeAndTotal($service->calculate(15300, 0, $qrPh)));
        $this->assertSame([3030, 303030], $this->feeAndTotal($service->calculate(300000, 0, $qrPh)));
    }

    /** The gateway's ceiling is on what it charges, fee included; a full voucher cover never reaches it. */
    public function test_a_charge_above_the_methods_maximum_is_refused(): void
    {
        $service = new CheckoutTotalService;

        $this->assertSame(0, $service->calculate(600000, 600000, $this->payNow())->feeBase);   // no limit on a full cover (checkout charges it no fee)

        try {
            $service->calculate(498000, 0, $this->payNow());   // S$4,980 + S$32.88 fee = S$5,012.88
            $this->fail('expected the S$5,000 ceiling to refuse the charge');
        } catch (PaymentAmountOutsideLimitsException $e) {
            $this->assertTrue($e->aboveMaximum);
            $this->assertSame('This payment method takes at most S$5,000.00. Please choose another method.', $e->getMessage());
        }
    }

    /** @return array{int, int} */
    private function feeAndTotal(CheckoutTotal $total): array
    {
        return [$total->transactionFee, $total->finalAmount];
    }
}
