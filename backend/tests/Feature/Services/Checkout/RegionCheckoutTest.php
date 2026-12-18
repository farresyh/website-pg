<?php

namespace Tests\Feature\Services\Checkout;

use App\Models\Campaign;
use App\Models\FxQuote;
use App\Models\Game;
use App\Models\Order;
use App\Models\PromoCode;
use App\Models\PromoCodeRedemption;
use App\Services\Campaign\PromoCustomer;
use App\Services\Order\OrderDraft;
use App\Services\Order\PaymentStatus;
use App\Services\Order\PlacedVia;
use App\Services\Payment\Charge;
use App\Services\Pricing\CheckoutTotal;
use App\Services\Pricing\FeeRounding;
use App\Services\Pricing\PaymentMethodFeeConfig;
use App\Services\Pricing\PricingBasis;
use App\Services\Pricing\PricingResolution;
use App\Services\Region\Region;
use App\Services\Region\RegionClosedException;
use App\Services\Region\RegionPrice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\Feature\Services\Payment\PaymentWindowTest;
use Tests\Support\ForeignCheckout;
use Tests\TestCase;

/**
 * ADR-154 2026-12-14 addendum, decisions 1–3 (PR 4b): a foreign order is
 * priced in its region's currency from the current quote, charged that
 * amount, and booked in MYR at the quote's mid with `selling_price` as the
 * remainder, so the MYR identity holds to the sen.
 */
class RegionCheckoutTest extends TestCase
{
    use ForeignCheckout;
    use RefreshDatabase;

    public function test_a_singapore_order_is_charged_in_sgd_and_booked_in_myr_at_the_quote(): void
    {
        $quote = $this->quote('SGD', self::SGD_PER_MYR);
        $gateway = $this->gateway();

        $order = Order::query()->findOrFail($this->service()->initiate($this->request(), $gateway)->id);

        // RM10.00 → S$3.16 (Presentment), + PayNow's S$0.20 minimum fee = S$3.36.
        $this->assertSame(['SG', 'SGD', $quote->id], [$order->region, $order->currency, $order->fx_quote_id]);
        $this->assertSame([316, 0, 0, 20, 336], [
            $order->charge_selling_minor, $order->charge_promo_minor, $order->charge_voucher_minor,
            $order->charge_fee_minor, $order->charge_amount_minor,
        ]);

        // The book at mid: S$3.36 → 1081 sen, S$0.20 → 64 sen; selling is the remainder.
        $this->assertSame([1081, 64, 0, 1017], [$order->final_amount, $order->transaction_fee, $order->voucher_discount, $order->selling_price]);
        $this->assertSame($order->final_amount, $order->selling_price - $order->voucher_discount + $order->transaction_fee);

        // The profit follows the booked price: the buffer and rounding are the platform's.
        $this->assertSame(900, $order->cost_price);
        $this->assertSame(117, $order->platform_profit);
        $this->assertSame(0, $order->affiliate_profit);

        $this->assertTrue($order->expectedCharge()->equals(new Charge('SGD', 336)));
        $this->assertTrue($gateway->received->charge->equals(new Charge('SGD', 336)));
        $this->assertSame('SG', $gateway->received->country);
    }

    /**
     * Item 229: a KOL code abroad. The customer sees the 5% off in SGD; the
     * code's budget, the redemption and the profit take its MYR book, so the
     * campaign panel and its RM budget stay in one currency.
     */
    public function test_a_kol_promo_on_a_singapore_order_discounts_in_sgd_and_spends_its_budget_in_myr(): void
    {
        $this->quote('SGD', self::SGD_PER_MYR);
        $game = Game::query()->create(['name' => 'MLBB', 'slug' => 'mlbb', 'is_active' => true]);
        $campaign = Campaign::query()->create(['affiliate_id' => $this->primaryAffiliate()->id, 'name' => 'KOL SG']);
        $code = PromoCode::query()->create(['campaign_id' => $campaign->id, 'code' => 'KOLSG', 'discount_percent' => 5, 'budget_sen' => 100_000, 'is_active' => true]);

        $order = Order::query()->findOrFail($this->service()->initiate($this->request([
            'gameId' => $game->id,
            'promoCode' => 'KOLSG',
            'promoCustomer' => PromoCustomer::at($game, 'buyer@example.com', null, '123456', '1234'),
        ]), $this->gateway())->id);

        // RM10.00 → S$3.16; 5% off is S$0.16; + S$0.20 fee = S$3.20.
        $this->assertSame([300, 16, 20, 320], [$order->charge_selling_minor, $order->charge_promo_minor, $order->charge_fee_minor, $order->charge_amount_minor]);
        $this->assertSame($code->id, $order->promo_code_id);
        $this->assertGreaterThan(0, $order->promo_discount_sen);
        $this->assertSame($order->final_amount, $order->selling_price - $order->voucher_discount + $order->transaction_fee);
        $this->assertSame($order->selling_price, $order->cost_price + $order->platform_profit + $order->affiliate_profit);
        $this->assertSame($order->promo_discount_sen, PromoCodeRedemption::query()->where('order_id', $order->id)->sole()->amount_sen);
    }

    /** ADR-022 2026-12-14 second addendum, decisions 1–3: PayNow's own 10-minute window, sent and kept. */
    public function test_the_payment_window_comes_from_the_method_and_is_kept_on_the_order(): void
    {
        $this->freezeSecond();
        PaymentWindowTest::qrMethod('paynow_a', 'SGD', 10, 480);
        $this->quote('SGD', self::SGD_PER_MYR);
        $gateway = $this->gateway();

        $order = Order::query()->findOrFail($this->service()->initiate($this->request(), $gateway)->id);

        $this->assertEquals(now()->addMinutes(10), $gateway->received->payableUntil);
        $this->assertEquals(now()->addMinutes(10), $order->payment_expires_at);
    }

    public function test_the_preview_shows_exactly_what_checkout_charges(): void
    {
        $this->quote('PHP', self::PHP_PER_MYR);
        $gcash = new PaymentMethodFeeConfig(2.3, 0, FeeRounding::Down, currency: 'PHP');

        $preview = $this->service()->previewTotal(
            costPriceSen: 900,
            standardSellingPriceSen: 1000,
            packageMarkupPercent: 0.0,
            affiliateMarkupPct: 0.0,
            paymentFeeConfig: $gcash,
            membershipId: null,
            voucherCode: null,
            customerEmail: 'buyer@example.com',
            customerPhoneMsisdn: null,
            region: Region::PH,
        );
        $order = $this->service()->initiate($this->request(['region' => Region::PH, 'paymentFeeConfig' => $gcash]), $this->gateway());

        $this->assertSame('PHP', $preview->currency);
        $this->assertSame(15600, $preview->sellingPriceMinor); // ₱156, a whole peso
        $this->assertSame($order->charge_amount_minor, $preview->finalAmountMinor);
        $this->assertSame($order->charge_fee_minor, $preview->transactionFeeMinor);
    }

    /**
     * 2026-12-17 pre-launch addendum, point 11: a quote published between the
     * preview and paying is the price charged. No quote id comes from the
     * client, so checkout prices at its own moment, never the preview's.
     */
    public function test_a_quote_published_after_the_preview_is_the_price_checkout_charges(): void
    {
        $this->quote('PHP', self::PHP_PER_MYR);
        $gcash = new PaymentMethodFeeConfig(2.3, 0, FeeRounding::Down, currency: 'PHP');
        $preview = $this->service()->previewTotal(costPriceSen: 900, standardSellingPriceSen: 1000, packageMarkupPercent: 0.0, affiliateMarkupPct: 0.0,
            paymentFeeConfig: $gcash, membershipId: null, voucherCode: null, customerEmail: 'buyer@example.com', customerPhoneMsisdn: null, region: Region::PH);

        $this->travel(1)->minutes();
        $newer = $this->quote('PHP', '15.6000000000');
        $order = $this->service()->initiate($this->request(['region' => Region::PH, 'paymentFeeConfig' => $gcash]), $this->gateway());

        $this->assertSame(15600, $preview->sellingPriceMinor);
        $this->assertSame($newer->id, $order->fx_quote_id);
        $this->assertSame(RegionPrice::at(Region::PH, now())->convert(1000), $order->charge_selling_minor);
        $this->assertGreaterThan($preview->sellingPriceMinor, $order->charge_selling_minor);
    }

    public function test_a_payment_method_in_another_currency_cannot_price_the_order(): void
    {
        $this->quote('SGD', self::SGD_PER_MYR);

        $this->expectException(LogicException::class);
        $this->service()->initiate($this->request(['paymentFeeConfig' => new PaymentMethodFeeConfig(0.0, 100)]), $this->gateway());
    }

    public function test_a_region_with_no_valid_quote_is_closed_and_writes_no_order(): void
    {
        FxQuote::query()->create([
            'currency' => 'SGD', 'local_per_myr' => self::SGD_PER_MYR, 'source' => 'hitpay_probe', 'buffer_bps' => 50,
            'valid_from' => now()->subDays(2), 'valid_until' => now()->subDay(),
        ]);

        try {
            $this->service()->initiate($this->request(), $this->gateway());
            $this->fail('A closed region must refuse.');
        } catch (RegionClosedException) {
            $this->assertSame(0, Order::query()->count());
        }
    }

    public function test_a_malaysian_order_keeps_no_charge_set(): void
    {
        $order = $this->service()->initiate($this->request([
            'region' => Region::MY,
            'paymentFeeConfig' => new PaymentMethodFeeConfig(0.0, 100),
        ]), $this->gateway());
        $order->refresh();

        $this->assertSame(['MY', 'MYR'], [$order->region, $order->currency]);
        $this->assertNull($order->charge_amount_minor);
        $this->assertSame([1000, 1100, 100], [$order->selling_price, $order->final_amount, $order->platform_profit]);
        $this->assertTrue($order->expectedCharge()->equals(Charge::myr(1100)));
    }

    /**
     * Decision 2's proof: across prices, fees, vouchers and both currencies,
     * the MYR book is balanced to the sen, the fee is never negative, and
     * the profit moves by exactly the booked price's difference.
     */
    /**
     * Every basis a foreign order can be priced on (2026-12-17 pre-launch addendum,
     * point 11): Night Market and Fixed (joki) are Malaysia's (`Region::sells()`),
     * and a reseller wallet is never foreign (the test below).
     */
    public function test_the_book_balances_for_every_charge(): void
    {
        mt_srand(1542);
        $regions = [
            [Region::SG, $this->quote('SGD', self::SGD_PER_MYR)],
            [Region::PH, $this->quote('PHP', self::PHP_PER_MYR)],
        ];

        foreach ($regions as [$region, $quote]) {
            $price = RegionPrice::at($region, now());

            for ($i = 0; $i < 600; $i++) {
                $myrSen = mt_rand(50, 2_000_000);
                $basis = [PricingBasis::Standard, PricingBasis::Member, PricingBasis::Affiliate][$i % 3];
                $affiliateProfit = $basis === PricingBasis::Affiliate ? 10 : 0;
                $member = $basis === PricingBasis::Member;
                $pricing = new PricingResolution($myrSen - 40, $member ? $myrSen + 50 : $myrSen, $myrSen, 40 - $affiliateProfit, $affiliateProfit, $basis,
                    normalSellingPriceSen: $member ? $myrSen + 50 : null, membershipId: $member ? 7 : null, memberDiscountPercent: $member ? 50.0 : null,
                    memberQuotaSen: $member ? $myrSen : null);
                $selling = $price->convert($myrSen);
                $voucher = mt_rand(0, 3) === 0 ? mt_rand(0, $selling) : 0;
                $fee = mt_rand(0, 2_000);
                $charge = new CheckoutTotal($selling, $voucher, $selling - $voucher, $fee, $selling - $voucher + $fee);

                // The voucher books at the MYR it carries (PR 5 addendum, point 4), not the rate.
                $voucherMyr = $voucher === 0 ? 0 : mt_rand(1, 3 * $myrSen);
                $booking = $price->book($pricing, $charge, $myrSen, $voucherMyr);
                $this->assertSame($voucherMyr, $booking->voucherDiscountSen);
                $booked = $booking->pricing;

                $this->assertSame($booking->finalAmountSen, $booked->sellingPriceSen - $booking->voucherDiscountSen + $booking->transactionFeeSen);
                $this->assertGreaterThanOrEqual(0, $booking->transactionFeeSen);
                $this->assertSame($booked->sellingPriceSen, $booked->costPriceSen + $booked->platformProfitSen + $booked->affiliateProfitSen);
                // The buffer and the rounding are the platform's; the affiliate keeps its MYR, the cost does not move.
                $this->assertSame($affiliateProfit, $booked->affiliateProfitSen);
                $this->assertSame($myrSen - 40, $booked->costPriceSen);
                $this->assertSame([$basis, $pricing->membershipId, $pricing->normalSellingPriceSen], [$booked->basis, $booked->membershipId, $booked->normalSellingPriceSen]);
                // A member's quota debit is booked once, in the region's units, on this quote (PR 5 point 7).
                $this->assertSame($member ? $price->convert($myrSen) : null, $booking->charge->memberQuotaMinor);
                $this->assertSame($charge->finalAmount, $booking->charge->amountMinor);
                $this->assertSame($quote->id, $booking->charge->fxQuoteId);
            }
        }
    }

    public function test_a_reseller_wallet_order_is_never_charged_in_another_currency(): void
    {
        $this->quote('SGD', self::SGD_PER_MYR);
        $booking = RegionPrice::at(Region::SG, now())->book(
            new PricingResolution(900, 1000, 1000, 100, 0, PricingBasis::ResellerWallet),
            new CheckoutTotal(316, 0, 316, 0, 316),
            1000,
        );

        $this->expectException(LogicException::class);
        new OrderDraft(
            pricing: $booking->pricing,
            idempotencyKey: 'k',
            customerEmail: 'r@example.com',
            customerName: 'R',
            customerPhone: null,
            playerId: '1',
            serverId: null,
            affiliateId: null,
            paymentStatus: PaymentStatus::Paid,
            paidAt: now(),
            paymentMethod: 'wallet',
            placedVia: PlacedVia::ResellerApi,
            walletResellerId: 1,
            charge: $booking->charge,
        );
    }
}
