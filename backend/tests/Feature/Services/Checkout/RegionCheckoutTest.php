<?php

namespace Tests\Feature\Services\Checkout;

use App\Models\FxQuote;
use App\Models\Order;
use App\Services\Campaign\CampaignService;
use App\Services\Checkout\CheckoutRequest;
use App\Services\Checkout\CheckoutService;
use App\Services\Membership\MembershipQuotaService;
use App\Services\Notification\CustomerNotificationService;
use App\Services\Order\OrderDraft;
use App\Services\Order\OrderFactory;
use App\Services\Order\OrderNumberService;
use App\Services\Order\PaymentStatus;
use App\Services\Order\PlacedVia;
use App\Services\Payment\Charge;
use App\Services\Payment\PaymentGateway;
use App\Services\Payment\PaymentRequest;
use App\Services\Payment\PaymentResponse;
use App\Services\Payment\PaymentWebhookEvent;
use App\Services\Pricing\CheckoutTotal;
use App\Services\Pricing\CheckoutTotalService;
use App\Services\Pricing\FeeRounding;
use App\Services\Pricing\MembershipPricingService;
use App\Services\Pricing\OrderPricingResolver;
use App\Services\Pricing\PaymentMethodFeeConfig;
use App\Services\Pricing\PricingBasis;
use App\Services\Pricing\PricingResolution;
use App\Services\Pricing\PricingService;
use App\Services\Region\Region;
use App\Services\Region\RegionClosedException;
use App\Services\Region\RegionPrice;
use App\Services\Voucher\InvalidVoucherException;
use App\Services\Voucher\VoucherService;
use App\Support\StorefrontBrand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use Tests\Feature\Services\Payment\PaymentWindowTest;
use Tests\TestCase;

/**
 * ADR-154 2026-12-14 addendum, decisions 1–3 (PR 4b): a foreign order is
 * priced in its region's currency from the current quote, charged that
 * amount, and booked in MYR at the quote's mid with `selling_price` as the
 * remainder, so the MYR identity holds to the sen.
 */
class RegionCheckoutTest extends TestCase
{
    use RefreshDatabase;

    /** HitPay's SGD mid of 2026-12-13 (the quote addendum's worked example). */
    private const SGD_PER_MYR = '0.3107596386';

    private const PHP_PER_MYR = '15.3486689053';

    private function quote(string $currency, string $localPerMyr): FxQuote
    {
        return FxQuote::query()->create([
            'currency' => $currency,
            'local_per_myr' => $localPerMyr,
            'source' => 'hitpay_probe',
            'buffer_bps' => 50,
            'valid_from' => now()->subHour(),
            'valid_until' => now()->addDay(),
        ]);
    }

    private function service(): CheckoutService
    {
        return new CheckoutService(
            new OrderPricingResolver(new PricingService, new MembershipPricingService(new PricingService)),
            new CheckoutTotalService,
            new OrderFactory(new OrderNumberService),
            app(VoucherService::class),
            new MembershipQuotaService,
            new StorefrontBrand,
            new CampaignService,
            app(CustomerNotificationService::class),
        );
    }

    /** PayNow: 0.9%, at least S$0.20, rounded down (HitPay). */
    private function payNow(): PaymentMethodFeeConfig
    {
        return new PaymentMethodFeeConfig(0.9, 0, FeeRounding::Down, minFeeMinor: 20, currency: 'SGD');
    }

    private function request(array $overrides = []): CheckoutRequest
    {
        return new CheckoutRequest(...array_merge([
            'customerEmail' => 'buyer@example.com',
            'customerName' => 'Buyer One',
            'customerPhone' => null,
            'playerId' => '123456',
            'serverId' => '1234',
            'costPriceSen' => 900,
            'standardSellingPriceSen' => 1000,
            'packageMarkupPercent' => 0.0,
            'affiliateMarkupPct' => 0.0,
            'paymentFeeConfig' => $this->payNow(),
            'paymentMethod' => 'paynow',
            'paymentGateway' => 'hitpay',
            'channelCode' => 'paynow_a',
            'idempotencyKey' => (string) Str::uuid(),
            'affiliateId' => $this->primaryAffiliate()->id,
            'region' => Region::SG,
        ], $overrides));
    }

    private function gateway(): PaymentGateway
    {
        return new class implements PaymentGateway
        {
            public ?PaymentRequest $received = null;

            public function createPayment(PaymentRequest $request): PaymentResponse
            {
                $this->received = $request;

                return PaymentResponse::success(['payment_request_id' => 'hp-1']);
            }

            public function getPayment(string $paymentRequestId): PaymentResponse
            {
                throw new RuntimeException('not used');
            }

            public function cancelPayment(string $paymentRequestId): PaymentResponse
            {
                throw new RuntimeException('not used');
            }

            public function verifyWebhookSignature(Request $request): bool
            {
                throw new RuntimeException('not used');
            }

            public function parseWebhookEvent(array $payload): PaymentWebhookEvent
            {
                throw new RuntimeException('not used');
            }
        };
    }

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

    public function test_a_foreign_order_takes_no_member_price_until_pr_5(): void
    {
        $this->quote('SGD', self::SGD_PER_MYR);
        $membershipId = 999_999; // never read: a foreign order prices as a guest

        $order = $this->service()->initiate($this->request(['membershipId' => $membershipId]), $this->gateway());

        $this->assertSame(PricingBasis::Standard, $order->fresh()->pricing_basis);
        $this->assertNull($order->membership_id);
    }

    public function test_a_foreign_order_refuses_a_voucher_until_pr_5(): void
    {
        $this->quote('SGD', self::SGD_PER_MYR);

        $this->expectException(InvalidVoucherException::class);
        $this->service()->initiate($this->request(['voucherCode' => 'ANYCODE']), $this->gateway());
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
    public function test_the_book_balances_for_every_charge(): void
    {
        mt_srand(1542);
        $regions = [
            [Region::SG, $this->quote('SGD', self::SGD_PER_MYR)],
            [Region::PH, $this->quote('PHP', self::PHP_PER_MYR)],
        ];

        foreach ($regions as [$region, $quote]) {
            $price = RegionPrice::at($region, now());

            for ($i = 0; $i < 500; $i++) {
                $myrSen = mt_rand(50, 2_000_000);
                $pricing = new PricingResolution($myrSen - 40, $myrSen, $myrSen, 30, 10, PricingBasis::Affiliate);
                $selling = $price->convert($myrSen);
                $voucher = mt_rand(0, 3) === 0 ? mt_rand(0, $selling) : 0;
                $fee = mt_rand(0, 2_000);
                $charge = new CheckoutTotal($selling, $voucher, $selling - $voucher, $fee, $selling - $voucher + $fee);

                $booking = $price->book($pricing, $charge, $myrSen);
                $booked = $booking->pricing;

                $this->assertSame($booking->finalAmountSen, $booked->sellingPriceSen - $booking->voucherDiscountSen + $booking->transactionFeeSen);
                $this->assertGreaterThanOrEqual(0, $booking->transactionFeeSen);
                $this->assertSame($booked->sellingPriceSen, $booked->costPriceSen + $booked->platformProfitSen + $booked->affiliateProfitSen);
                $this->assertSame(10, $booked->affiliateProfitSen);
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
