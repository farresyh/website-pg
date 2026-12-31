<?php

namespace Tests\Feature\Region;

use App\Models\AdminUser;
use App\Models\Game;
use App\Models\Order;
use App\Models\OrderDeliveryLeg;
use App\Models\Package;
use App\Models\PlatformSettings;
use App\Models\Supplier;
use App\Models\Voucher;
use App\Models\VoucherRedemption;
use App\Services\Fulfillment\OrderSettlementService;
use App\Services\NightMarket\NightMarketOffer;
use App\Services\NightMarket\NightMarketTerms;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\PaymentStatus;
use App\Services\Pricing\FeeRounding;
use App\Services\Pricing\PaymentMethodFeeConfig;
use App\Services\Region\Region;
use App\Services\Voucher\InvalidVoucherException;
use App\Services\Voucher\VoucherService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Tests\Support\ForeignCheckout;
use Tests\TestCase;

/**
 * ADR-154 2026-12-15 PR 5 addendum, points 1–6 and 12 (PR 5a): a voucher keeps
 * its MYR book beside its own units; it is used only in its own currency; a
 * foreign order is compensated in its charge currency; the voucher-paid part
 * of revenue is the voucher's carrying MYR (IFRIC 22), so no voucher FX arises.
 */
class ForeignVoucherTest extends TestCase
{
    use ForeignCheckout;
    use RefreshDatabase;

    private int $adminId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->marketingVoucherEnvelope();
        $this->adminId = AdminUser::factory()->create(['role' => 'admin'])->id;
    }

    /** An SGD voucher worth `$local` cents, booked at `$myr` sen (the source order's MYR). */
    private function sgdVoucher(int $local, int $myr, array $overrides = []): Voucher
    {
        return Voucher::query()->create(array_merge([
            'source' => Voucher::SOURCE_CUSTOMER_CASH,
            'affiliate_id' => $this->primaryAffiliate()->id,
            'code' => 'VC-SG-'.uniqid(),
            'customer_email' => 'buyer@example.com',
            'currency' => 'SGD',
            'amount' => $myr,
            'remaining' => $myr,
            'charge_amount_minor' => $local,
            'charge_remaining_minor' => $local,
            'status' => 'active',
            'reason' => 'test',
            'created_by' => $this->adminId,
        ], $overrides));
    }

    public function test_an_sgd_voucher_pays_an_sgd_order_at_its_carrying_myr(): void
    {
        $this->quote('SGD', self::SGD_PER_MYR);
        $voucher = $this->sgdVoucher(100, 322);

        $order = $this->service()->initiate($this->request(['voucherCode' => $voucher->code]), $this->gateway())->fresh();

        // The charge: S$3.16 − S$1.00 + S$0.20 (PayNow's minimum) = S$2.36.
        $this->assertSame([316, 100, 20, 236], [$order->charge_selling_minor, $order->charge_voucher_minor, $order->charge_fee_minor, $order->charge_amount_minor]);
        // The book: the voucher at the MYR it carried.
        $this->assertSame(322, $order->voucher_discount);
        $this->assertSame($order->final_amount, $order->selling_price - $order->voucher_discount + $order->transaction_fee);

        $redemption = VoucherRedemption::query()->where('order_id', $order->id)->sole();
        $this->assertSame([322, 100], [$redemption->amount, $redemption->charge_amount_minor]);
        $this->assertSame([0, 0, 'exhausted'], [$voucher->fresh()->remaining, $voucher->fresh()->charge_remaining_minor, $voucher->fresh()->status]);
    }

    public function test_the_voucher_discount_is_the_stored_myr_not_the_rate(): void
    {
        $this->quote('SGD', self::SGD_PER_MYR);
        // Issued when SGD was weaker: S$1.00 carried RM3.00, today it converts to RM3.22.
        $voucher = $this->sgdVoucher(100, 300);

        $order = $this->service()->initiate($this->request(['voucherCode' => $voucher->code]), $this->gateway())->fresh();

        $this->assertSame(300, $order->voucher_discount);
        $this->assertSame($order->final_amount, $order->selling_price - 300 + $order->transaction_fee);
    }

    public function test_a_voucher_is_used_only_in_its_own_currency(): void
    {
        $this->quote('SGD', self::SGD_PER_MYR);
        $myr = Voucher::query()->create([
            'source' => Voucher::SOURCE_CUSTOMER_CASH, 'affiliate_id' => $this->primaryAffiliate()->id, 'code' => 'VC-MY-1',
            'customer_email' => 'buyer@example.com', 'amount' => 500, 'remaining' => 500, 'status' => 'active', 'reason' => 't', 'created_by' => $this->adminId,
        ]);
        $sgd = $this->sgdVoucher(100, 322);

        $this->assertThrows(fn () => $this->service()->initiate($this->request(['voucherCode' => $myr->code]), $this->gateway()), InvalidVoucherException::class);
        $this->assertThrows(fn () => $this->service()->initiate($this->request([
            'voucherCode' => $sgd->code, 'region' => Region::MY, 'paymentFeeConfig' => new PaymentMethodFeeConfig(0.0, 100),
        ]), $this->gateway()), InvalidVoucherException::class);
    }

    public function test_a_foreign_voucher_is_never_redeemed_without_its_myr(): void
    {
        $voucher = $this->sgdVoucher(100, 322);
        $order = Order::factory()->create();

        $this->expectException(LogicException::class);
        app(VoucherService::class)->redeem($voucher->id, $order->id, 100, 'buyer@example.com', null, $voucher->affiliate_id);
    }

    public function test_a_redeem_whose_myr_moved_since_the_price_is_refused(): void
    {
        $voucher = $this->sgdVoucher(500, 1600);
        $order = Order::factory()->create();

        $this->expectException(InvalidVoucherException::class);
        app(VoucherService::class)->redeem($voucher->id, $order->id, 100, 'buyer@example.com', null, $voucher->affiliate_id, currency: 'SGD', expectedMyrSen: 999);
    }

    /** Point 2: over any sequence of uses and restores, the MYR taken off a voucher is exactly its book. */
    public function test_the_myr_of_a_vouchers_uses_sums_to_its_book(): void
    {
        mt_srand(2026);
        $service = app(VoucherService::class);

        for ($run = 0; $run < 40; $run++) {
            $local = mt_rand(1, 50_000);
            $myr = mt_rand(1, 200_000);
            $voucher = $this->sgdVoucher($local, $myr);

            while (($fresh = $voucher->fresh())->charge_remaining_minor > 0) {
                $use = mt_rand(1, $fresh->charge_remaining_minor);
                $order = Order::factory()->create();
                $service->redeem($voucher->id, $order->id, $use, 'buyer@example.com', null, $voucher->affiliate_id, currency: 'SGD', expectedMyrSen: $fresh->myrShareOf($use));

                if (mt_rand(0, 4) === 0) {
                    $redemption = VoucherRedemption::query()->where('order_id', $order->id)->sole();
                    $back = mt_rand(1, $use);
                    $service->restore($order->id, $back, intdiv($redemption->amount * $back, $use));
                }
            }

            $fresh = $voucher->fresh();
            $this->assertSame(0, $fresh->remaining, "run {$run}: the book must empty with the local balance");
            $net = VoucherRedemption::query()->where('voucher_id', $voucher->id)->get()->sum(fn (VoucherRedemption $r) => $r->amount - (int) $r->restored_amount);
            $this->assertSame($myr, $net, "run {$run}");
        }
    }

    public function test_a_merge_keeps_both_books_and_refuses_mixed_currencies(): void
    {
        $a = $this->sgdVoucher(100, 322);
        $b = $this->sgdVoucher(200, 650);

        $target = app(VoucherService::class)->merge([$a->id, $b->id], 'merge', $this->adminId, null);

        $this->assertSame(['SGD', 300, 972], [$target->currency, $target->charge_remaining_minor, $target->remaining]);

        $c = $this->sgdVoucher(100, 322);
        $myr = Voucher::query()->create([
            'source' => Voucher::SOURCE_CUSTOMER_CASH, 'affiliate_id' => $c->affiliate_id, 'code' => 'VC-MY-2',
            'customer_email' => 'buyer@example.com', 'amount' => 500, 'remaining' => 500, 'status' => 'active', 'reason' => 't', 'created_by' => $this->adminId,
        ]);
        $this->expectException(InvalidVoucherException::class);
        app(VoucherService::class)->merge([$c->id, $myr->id], 'merge', $this->adminId, null);
    }

    public function test_a_foreign_voucher_is_never_refunded_in_cash(): void
    {
        $voucher = $this->sgdVoucher(100, 322);

        $this->expectException(InvalidVoucherException::class);
        app(VoucherService::class)->refundInCash($voucher, $this->adminId, now('Asia/Kuala_Lumpur')->toDateString(), [
            'bank_name' => 'B', 'bank_account_no' => '1', 'bank_account_holder' => 'H', 'bank_reference' => 'R',
        ], UploadedFile::fake()->create('proof.pdf', 10, 'application/pdf'), 'r');
    }

    /** Item 229: the admin sees a foreign voucher in its own currency, and no Refund button, from the one rule the refund obeys. */
    public function test_the_admin_sees_a_foreign_voucher_in_its_currency_and_no_cash_refund(): void
    {
        $sg = $this->sgdVoucher(1000, 3220);
        $sg->update(['charge_remaining_minor' => 250, 'remaining' => 805]);
        $my = Voucher::query()->create(['source' => Voucher::SOURCE_CUSTOMER_CASH, 'affiliate_id' => $this->primaryAffiliate()->id, 'code' => 'VC-MY-1',
            'customer_email' => 'buyer@example.com', 'amount' => 500, 'remaining' => 500, 'status' => 'active', 'reason' => 'test']);
        Sanctum::actingAs(AdminUser::query()->findOrFail($this->adminId));

        $rows = collect($this->getJson('/api/vouchers')->assertOk()->json('vouchers'))->keyBy('code');
        $this->assertSame(['amount' => 'S$10.00', 'remaining' => 'S$2.50'], $rows[$sg->code]['charge']);
        $this->assertFalse($rows[$sg->code]['can_cash_refund']);
        $this->assertNull($rows['VC-MY-1']['charge']);
        $this->assertTrue($rows['VC-MY-1']['can_cash_refund']);
        $this->assertFalse($this->getJson("/api/vouchers/{$sg->id}")->json('voucher.can_cash_refund'));
        $this->assertSame($sg->fresh()->cashRefundRefusal(), "Voucher {$sg->code} is in SGD, so it can only be spent, not refunded in cash.");
        $this->assertNull($my->fresh()->cashRefundRefusal());
    }

    /** A foreign order as checkout books it: S$3.16 − S$1.00 voucher + S$0.20 fee = S$2.36; MYR 1017 − 322 + 64 = 759. */
    private function sgOrder(array $overrides = []): Order
    {
        return Order::factory()->create(array_merge([
            'customer_email' => 'buyer@example.com',
            'affiliate_id' => $this->primaryAffiliate()->id,
            'region' => 'SG', 'currency' => 'SGD', 'fx_rate' => self::SGD_PER_MYR,
            'selling_price' => 1017, 'voucher_discount' => 322, 'transaction_fee' => 64, 'final_amount' => 759,
            'charge_selling_minor' => 316, 'charge_promo_minor' => 0, 'charge_voucher_minor' => 100, 'charge_fee_minor' => 20, 'charge_amount_minor' => 236,
            'payment_status' => PaymentStatus::Paid, 'delivery_status' => DeliveryStatus::Failed,
        ], $overrides));
    }

    public function test_a_failed_foreign_order_is_compensated_in_its_charge_currency(): void
    {
        $order = $this->sgOrder();
        $paidWith = $this->sgdVoucher(100, 322);
        app(VoucherService::class)->redeem($paidWith->id, $order->id, 100, 'buyer@example.com', null, $order->affiliate_id, currency: 'SGD', expectedMyrSen: 322);

        $voucher = app(OrderSettlementService::class)->settle($order, $this->adminId)->voucher;

        // What was paid less the fee: S$2.16, booked at the order's own MYR (759 − 64).
        $this->assertSame(['SGD', 216, 216, 695, 695], [$voucher->currency, $voucher->charge_amount_minor, $voucher->charge_remaining_minor, $voucher->amount, $voucher->remaining]);
        $this->assertSame([100, 322], [$paidWith->fresh()->charge_remaining_minor, $paidWith->fresh()->remaining]);
        $this->assertSame($order->selling_price, $order->fresh()->compensationAmountSen(), 'a full failure keeps no revenue');
    }

    public function test_a_partial_foreign_order_restores_the_orders_own_share_in_both_books(): void
    {
        $supplier = Supplier::query()->create(['name' => 'Digiflazz', 'slug' => 'digiflazz', 'api_config' => [], 'currency' => 'MYR']);
        $game = Game::query()->create(['name' => 'MLBB', 'slug' => 'mlbb-sg']);
        $leg = fn (string $ref) => Package::query()->create(['game_id' => $game->id, 'name' => $ref, 'denomination' => 1, 'cost_price' => 1, 'standard_selling_price' => 1, 'markup_percent' => 0, 'supplier_id' => $supplier->id, 'supplier_package_ref' => $ref]);
        $order = $this->sgOrder(['delivery_status' => DeliveryStatus::PartiallyDelivered, 'game_id' => $game->id]);
        OrderDeliveryLeg::query()->create(['order_id' => $order->id, 'component_package_id' => $leg('A')->id, 'supplier_id' => $supplier->id, 'leg_number' => 1, 'status' => DeliveryStatus::Delivered->value, 'selling_price_sen' => 3000, 'real_cost_price_sen' => 1]);
        OrderDeliveryLeg::query()->create(['order_id' => $order->id, 'component_package_id' => $leg('B')->id, 'supplier_id' => $supplier->id, 'leg_number' => 2, 'status' => DeliveryStatus::Failed->value, 'selling_price_sen' => 2000]);
        $paidWith = $this->sgdVoucher(100, 322);
        app(VoucherService::class)->redeem($paidWith->id, $order->id, 100, 'buyer@example.com', null, $order->affiliate_id, currency: 'SGD', expectedMyrSen: 322);

        $voucher = app(OrderSettlementService::class)->settle($order->fresh(), $this->adminId)->voucher;

        // 40% undelivered. Cash: S$2.16 → S$0.86, MYR 695 → 278. Voucher: S$1.00 → S$0.40, MYR 322 → 129.
        $this->assertSame([86, 278], [$voucher->charge_amount_minor, $voucher->amount]);
        $this->assertSame([40, 129], [$paidWith->fresh()->charge_remaining_minor, $paidWith->fresh()->remaining]);
        $this->assertSame(278 + 129, $order->fresh()->compensationAmountSen());

        // The restored share is the order's own: using what came back takes exactly what was given back.
        $this->assertSame(129, $paidWith->fresh()->myrShareOf(40));
    }

    /**
     * PR 7-prep A2: a cash share too small for a local unit issues no voucher,
     * so its MYR is not compensation either: the kept revenue the profit is
     * built from is the selling price less what was actually given back.
     */
    public function test_a_cash_share_below_one_local_unit_stays_in_revenue(): void
    {
        $supplier = Supplier::query()->create(['name' => 'Digiflazz', 'slug' => 'digiflazz', 'api_config' => [], 'currency' => 'MYR']);
        $game = Game::query()->create(['name' => 'MLBB', 'slug' => 'mlbb-sg']);
        $leg = fn (string $ref) => Package::query()->create(['game_id' => $game->id, 'name' => $ref, 'denomination' => 1, 'cost_price' => 1, 'standard_selling_price' => 1, 'markup_percent' => 0, 'supplier_id' => $supplier->id, 'supplier_package_ref' => $ref]);
        // S$3.16 − S$3.15 voucher + S$0.20 fee = S$0.21; MYR 1017 − 1014 + 64 = 67.
        $order = $this->sgOrder([
            'delivery_status' => DeliveryStatus::PartiallyDelivered, 'game_id' => $game->id,
            'voucher_discount' => 1014, 'final_amount' => 67, 'charge_voucher_minor' => 315, 'charge_amount_minor' => 21,
            'platform_profit' => 100, 'affiliate_profit' => 0,
        ]);
        OrderDeliveryLeg::query()->create(['order_id' => $order->id, 'component_package_id' => $leg('A')->id, 'supplier_id' => $supplier->id, 'leg_number' => 1, 'status' => DeliveryStatus::Delivered->value, 'selling_price_sen' => 3000, 'real_cost_price_sen' => 1]);
        OrderDeliveryLeg::query()->create(['order_id' => $order->id, 'component_package_id' => $leg('B')->id, 'supplier_id' => $supplier->id, 'leg_number' => 2, 'status' => DeliveryStatus::Failed->value, 'selling_price_sen' => 2000]);
        $paidWith = $this->sgdVoucher(315, 1014);
        app(VoucherService::class)->redeem($paidWith->id, $order->id, 315, 'buyer@example.com', null, $order->affiliate_id, currency: 'SGD', expectedMyrSen: 1014);

        // 40% undelivered: cash S$0.01 → 0 cents (MYR 3 → 1 sen), voucher S$3.15 → S$1.26.
        $this->assertNull(app(OrderSettlementService::class)->settle($order->fresh(), $this->adminId)->voucher);

        $settled = $order->fresh();
        $kept = $settled->selling_price - $settled->compensationAmountSen();
        $this->assertSame(Order::residualProfit($kept, 1, 0), $settled->platform_profit, 'the profit keeps the sen no voucher gave back');
    }

    /**
     * PR 7-prep A1: the use that takes a voucher's last MYR sen can leave a few
     * local units behind (₱12.05 carrying 79 sen, ₱12 used = 79 sen). Those
     * units are still the customer's, and spending them books MYR 0.
     */
    public function test_local_units_left_after_the_last_myr_sen_still_pay_an_order(): void
    {
        $this->quote('PHP', self::PHP_PER_MYR);
        $voucher = $this->sgdVoucher(1205, 79, ['currency' => 'PHP']);
        app(VoucherService::class)->redeem($voucher->id, Order::factory()->create()->id, 1200, 'buyer@example.com', null, $voucher->affiliate_id, currency: 'PHP', expectedMyrSen: $voucher->myrShareOf(1200));
        $this->assertSame([5, 0], [$voucher->fresh()->charge_remaining_minor, $voucher->fresh()->remaining]);

        $order = $this->service()->initiate($this->request([
            'voucherCode' => $voucher->code, 'region' => Region::PH, 'channelCode' => 'qrph_a', 'paymentMethod' => 'qrph',
            'paymentFeeConfig' => new PaymentMethodFeeConfig(1.0, 0, FeeRounding::Down, minFeeMinor: 2000, currency: 'PHP'),
        ]), $this->gateway())->fresh();

        $this->assertSame([5, 0], [$order->charge_voucher_minor, $order->voucher_discount]);
        $this->assertSame($order->final_amount, $order->selling_price - $order->voucher_discount + $order->transaction_fee);
        $this->assertSame([0, 0, 'exhausted'], [$voucher->fresh()->charge_remaining_minor, $voucher->fresh()->remaining, $voucher->fresh()->status]);
    }

    public function test_a_malaysian_order_is_compensated_exactly_as_before(): void
    {
        $order = Order::factory()->create([
            'payment_status' => PaymentStatus::Paid, 'delivery_status' => DeliveryStatus::Failed,
            'selling_price' => 1500, 'voucher_discount' => 500, 'transaction_fee' => 50, 'final_amount' => 1050,
        ]);
        $paidWith = Voucher::query()->create([
            'affiliate_id' => $order->affiliate_id, 'code' => 'VC-MY-PAY', 'customer_email' => $order->customer_email,
            'amount' => 500, 'remaining' => 500, 'status' => 'active', 'reason' => 't', 'created_by' => $this->adminId,
        ]);
        app(VoucherService::class)->redeem($paidWith->id, $order->id, 500, $order->customer_email, null, $order->affiliate_id);

        $voucher = app(OrderSettlementService::class)->settle($order, $this->adminId)->voucher;

        $this->assertSame(['MYR', 1000, null], [$voucher->currency, $voucher->amount, $voucher->charge_amount_minor]);
        $this->assertSame(500, $paidWith->fresh()->remaining);
        $this->assertNull(VoucherRedemption::query()->where('order_id', $order->id)->sole()->charge_restored_minor);
    }

    /** Point 12: Night Market stays Malaysia-only. */
    public function test_a_foreign_order_refuses_a_night_market_card(): void
    {
        $this->quote('SGD', self::SGD_PER_MYR);
        $offer = new NightMarketOffer(1, 'buyer@example.com', 100, false, NightMarketTerms::from(PlatformSettings::current()));

        $this->expectException(LogicException::class);
        $this->service()->initiate($this->request(['nightMarket' => $offer]), $this->gateway());
    }
}
