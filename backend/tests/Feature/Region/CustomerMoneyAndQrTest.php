<?php

namespace Tests\Feature\Region;

use App\Events\OrderStatusUpdated;
use App\Models\FxQuote;
use App\Models\MembershipCheckoutAttempt;
use App\Models\Order;
use App\Models\PaymentHandoff;
use App\Services\Accounting\TransactionRegisterService;
use App\Services\Notification\OrderPaymentReceiptMessage;
use App\Services\Notification\OrderStatusCard;
use App\Services\Order\CustomerOrderPayload;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\PaymentStatus;
use App\Services\Payment\Charge;
use App\Services\Payment\PaymentQr;
use App\Services\Region\RegionPrice;
use App\Services\Tracking\PurchaseEvent;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Services\Payment\PaymentWindowTest;
use Tests\TestCase;

/**
 * ADR-154 2026-12-14 4c addendum (PR 4c-1b) and ADR-022 2026-12-14 second
 * addendum, decisions 7–8: a customer reads every amount in the currency
 * they paid in, and a Pending QR order carries our own QR.
 */
class CustomerMoneyAndQrTest extends TestCase
{
    use RefreshDatabase;

    private const EMV = '00020101021226370009SG.PAYNOW010120213202612140001A0301004072026121452040000530370254043.365802SG5909PEKANGAME6009SINGAPORE6304ABCD';

    /** A Singapore order as PR 4b books it: S$3.16 + S$0.20 fee = S$3.36, booked 1081 sen. */
    private function sgOrder(array $overrides = []): Order
    {
        return Order::query()->create(array_merge([
            'placed_via' => 'storefront',
            'affiliate_id' => $this->primaryAffiliate()->id,
            'order_number' => 'PG-'.strtoupper(uniqid()),
            'customer_email' => 'buyer@example.com',
            'player_id' => '123456',
            'cost_price' => 900,
            'standard_selling_price' => 1000,
            'selling_price' => 1017,
            'transaction_fee' => 64,
            'final_amount' => 1081,
            'platform_profit' => 117,
            'affiliate_profit' => 0,
            'payment_status' => PaymentStatus::Pending->value,
            'delivery_status' => DeliveryStatus::NotStarted->value,
            'payment_method' => 'qr',
            'payment_gateway' => 'hitpay',
            'channel_code' => 'paynow_a',
            'payment_ref' => 'hp-'.uniqid(),
            'payment_expires_at' => now()->addMinutes(10),
            'region' => 'SG',
            'currency' => 'SGD',
            'charge_selling_minor' => 316,
            'charge_promo_minor' => 0,
            'charge_voucher_minor' => 0,
            'charge_fee_minor' => 20,
            'charge_amount_minor' => 336,
        ], $overrides));
    }

    public function test_money_is_formatted_once_for_every_currency(): void
    {
        $this->assertSame('RM1,234.50', Money::format(Charge::myr(123450)));
        $this->assertSame('S$3.36', Money::format(new Charge('SGD', 336)));
        $this->assertSame('₱100.00', Money::format(new Charge('PHP', 10000)));
        $this->assertSame('−RM1.00', Money::format(Charge::myr(-100)));
        // A currency no region sells in shows its code (storefront money.test.ts mirrors these).
        $this->assertSame('USD 10.50', Money::format(new Charge('USD', 1050)));
        $this->assertSame('3.36', Money::decimal(new Charge('SGD', 336)));
        $this->assertSame(['minor' => 336, 'currency' => 'SGD', 'display' => 'S$3.36'], Money::json(new Charge('SGD', 336)));
    }

    public function test_the_status_payload_shows_a_foreign_order_in_its_own_currency_and_a_malaysian_one_in_ringgit(): void
    {
        $sg = CustomerOrderPayload::for($this->sgOrder());

        $this->assertSame(['S$3.16', 'S$0.20', 'S$3.36'], [
            $sg['selling_price_money']['display'], $sg['transaction_fee_money']['display'], $sg['final_amount_money']['display'],
        ]);
        $this->assertArrayNotHasKey('final_amount', $sg, 'the MYR book never reaches the customer (item 226)');

        $my = CustomerOrderPayload::for($this->sgOrder([
            'region' => 'MY', 'currency' => 'MYR', 'charge_selling_minor' => null, 'charge_promo_minor' => null,
            'charge_voucher_minor' => null, 'charge_fee_minor' => null, 'charge_amount_minor' => null,
        ]));
        $this->assertSame(['minor' => 1081, 'currency' => 'MYR', 'display' => 'RM10.81'], $my['final_amount_money']);

        // PR 7b addendum, point 4: the unprefixed status page links in the order's region.
        $this->assertSame(['SG', 'MY'], [$sg['region'], $my['region']]);
    }

    public function test_a_pending_qr_order_carries_our_qr_until_it_ends_then_says_it_ended(): void
    {
        $this->freezeSecond();
        PaymentWindowTest::qrMethod('paynow_a', 'SGD', 10, 480);
        $order = $this->sgOrder();
        PaymentHandoff::remember('hitpay', $order->payment_ref, PaymentHandoff::KIND_QR, self::EMV);

        $qr = PaymentQr::forOrder($order);
        $this->assertSame(self::EMV, $qr['payload']);
        $this->assertSame('S$3.36', $qr['amount']['display']);
        $this->assertSame(now()->addSeconds(480)->toISOString(), $qr['expires_at']);
        $this->assertSame($qr, CustomerOrderPayload::for($order)['payment_qr']);

        $this->travel(481)->seconds();
        $ended = PaymentQr::forOrder($order);
        $this->assertNull($ended['payload'], 'the order is still Pending: the page says the QR ended');
        $this->assertSame($qr['expires_at'], $ended['expires_at']);

        $order->update(['payment_status' => PaymentStatus::Paid->value]);
        $this->assertNull(PaymentQr::forOrder($order->fresh()));
    }

    public function test_an_order_paid_by_link_has_no_qr(): void
    {
        $order = $this->sgOrder();
        PaymentHandoff::remember('hitpay', $order->payment_ref, PaymentHandoff::KIND_URL, 'https://wallet.example/pay');

        $this->assertNull(PaymentQr::forOrder($order));
    }

    public function test_a_qr_with_no_lifetime_on_its_row_lives_for_the_payment_window(): void
    {
        $order = $this->sgOrder(['channel_code' => 'no_row']);
        PaymentHandoff::remember('hitpay', $order->payment_ref, PaymentHandoff::KIND_QR, self::EMV);

        $this->assertSame($order->payment_expires_at->toISOString(), PaymentQr::forOrder($order)['expires_at']);
    }

    public function test_the_qr_image_is_served_only_while_the_qr_can_be_paid(): void
    {
        PaymentWindowTest::qrMethod('paynow_a', 'SGD', 10, 480);
        $order = $this->sgOrder();
        PaymentHandoff::remember('hitpay', $order->payment_ref, PaymentHandoff::KIND_QR, self::EMV);

        $this->get("/api/track-order/{$order->order_number}/qr.svg")->assertOk()
            ->assertHeader('Content-Type', 'image/svg+xml')->assertSee('<svg', false);
        $this->get('/api/track-order/PG-NOSUCHORDER/qr.svg')->assertNotFound();

        $this->travel(481)->seconds();
        $this->get("/api/track-order/{$order->order_number}/qr.svg")->assertNotFound();
    }

    public function test_the_broadcast_stays_far_below_reverbs_message_limit_with_a_qr(): void
    {
        PaymentWindowTest::qrMethod('paynow_a', 'SGD', 10, 480);
        $order = $this->sgOrder();
        PaymentHandoff::remember('hitpay', $order->payment_ref, PaymentHandoff::KIND_QR, self::EMV);

        $bytes = strlen(json_encode((new OrderStatusUpdated($order))->broadcastWith()));

        $this->assertLessThan(5000, $bytes, 'Reverb drops a message over 10,000 bytes');
    }

    public function test_the_receipt_and_the_whatsapp_card_name_what_was_paid_in_its_currency(): void
    {
        $order = $this->sgOrder(['payment_status' => PaymentStatus::Paid->value, 'paid_at' => now()]);

        $lines = OrderPaymentReceiptMessage::amountLines($order, afterFailure: false);
        $this->assertSame([['Price', 316], ['Transaction fee', 20]], $lines);
        $this->assertSame(336, array_sum(array_column($lines, 1)));

        $card = OrderStatusCard::render($order, ['name' => 'PekanGame', 'host' => 'pekangame.space', 'origin' => 'https://pekangame.space']);
        $this->assertStringContainsString('S$3.36', $card);
        $this->assertStringNotContainsString('RM10.81', $card);
    }

    /** PR 7-prep B3: a foreign member's saving is named in the currency paid, at the order's own quote. */
    public function test_a_foreign_member_saving_is_in_the_currency_paid(): void
    {
        $quote = FxQuote::query()->create(['currency' => 'SGD', 'local_per_myr' => '0.3107596386', 'source' => 'hitpay_probe', 'buffer_bps' => 50, 'valid_from' => now()->subDay(), 'valid_until' => now()->subHour()]);
        // Standard RM11.00 converts to S$3.47; the member paid S$3.16.
        $order = $this->sgOrder(['payment_status' => PaymentStatus::Paid->value, 'paid_at' => now(), 'fx_quote_id' => $quote->id,
            'member_discount_percent' => 10, 'normal_selling_price' => 1100]);

        $lines = OrderPaymentReceiptMessage::amountLines($order, afterFailure: false);

        $this->assertContains(['Member price (you saved S$0.31)', null], $lines);
    }

    /** PR 7-prep B5: a foreign membership subscription is tracked in the currency paid. */
    public function test_membership_tracking_reports_the_currency_paid(): void
    {
        $attempt = (new MembershipCheckoutAttempt)->forceFill(['id' => 7, 'subscription_number' => 'MB-1', 'currency' => 'SGD', 'charge_amount_minor' => 650, 'total_charged_sen' => 2092]);

        $this->assertTrue(PurchaseEvent::fromMembershipAttempt($attempt)->value->equals(new Charge('SGD', 650)));
    }

    public function test_purchase_tracking_reports_the_currency_paid(): void
    {
        $event = PurchaseEvent::fromOrder($this->sgOrder());

        $this->assertTrue($event->value->equals(new Charge('SGD', 336)));
        $this->assertSame(3.36, $event->valueMajor());
    }

    public function test_a_public_price_gets_its_money_object_after_the_cache(): void
    {
        $row = RegionPrice::malaysia()->withMoney(['selling_price_sen' => 1050, 'member_price_sen' => null, 'name' => 'x'], ['selling_price_sen', 'member_price_sen']);

        $this->assertSame(['minor' => 1050, 'currency' => 'MYR', 'display' => 'RM10.50'], $row['selling_price_money']);
        // A null price stays null under its new name; the MYR `*_sen` keys are gone (PRD item 117).
        $this->assertNull($row['member_price_money']);
        $this->assertSame(['name', 'selling_price_money', 'member_price_money'], array_keys($row));
        $this->assertArrayNotHasKey('selling_price_money', RegionPrice::malaysia()->withMoney(['name' => 'x'], ['selling_price_sen']));
    }

    /** 2026-12-17 pre-launch addendum, point 4: centavos left to pay are not "covered by voucher", though they book as MYR 0. */
    public function test_a_charge_left_in_local_units_is_not_covered_by_voucher_even_at_myr_zero(): void
    {
        $left = $this->sgOrder(['final_amount' => 0, 'selling_price' => 0, 'transaction_fee' => 0, 'voucher_discount' => 1000,
            'region' => 'PH', 'currency' => 'PHP', 'channel_code' => 'gcash_a', 'charge_selling_minor' => 1505, 'charge_voucher_minor' => 1500,
            'charge_fee_minor' => 0, 'charge_amount_minor' => 5]);
        $covered = $this->sgOrder(['final_amount' => 0, 'charge_selling_minor' => 336, 'charge_voucher_minor' => 336, 'charge_fee_minor' => 0, 'charge_amount_minor' => 0]);
        $malaysian = $this->sgOrder(['final_amount' => 0, 'region' => 'MY', 'currency' => 'MYR', 'charge_selling_minor' => null,
            'charge_promo_minor' => null, 'charge_voucher_minor' => null, 'charge_fee_minor' => null, 'charge_amount_minor' => null]);

        $this->assertFalse($left->isCoveredByVoucher());
        $this->assertSame('hitpay', $left->fundingSource());
        $this->assertTrue($covered->isCoveredByVoucher());
        $this->assertSame('voucher', $covered->fundingSource());
        $this->assertTrue($malaysian->isCoveredByVoucher());
    }

    /** 2026-12-17 pre-launch addendum, point 9: the accountant's register names a foreign order's charge beside its MYR book. */
    public function test_the_register_names_a_foreign_orders_charge_beside_its_myr_book(): void
    {
        $this->sgOrder(['payment_status' => PaymentStatus::Paid->value, 'paid_at' => now(), 'order_number' => 'PG-SGREG']);
        $this->sgOrder(['payment_status' => PaymentStatus::Paid->value, 'paid_at' => now(), 'order_number' => 'PG-MYREG', 'region' => 'MY', 'currency' => 'MYR',
            'charge_selling_minor' => null, 'charge_promo_minor' => null, 'charge_voucher_minor' => null, 'charge_fee_minor' => null, 'charge_amount_minor' => null]);

        $rows = collect(app(TransactionRegisterService::class)->rows(now()->subDay(), now()->addDay(), 'order'))->keyBy('reference');

        $this->assertSame(['SGD', '3.36', 1081], [$rows['PG-SGREG']['currency'], $rows['PG-SGREG']['amount_foreign'], $rows['PG-SGREG']['charged_sen']]);
        $this->assertSame(['MYR', null], [$rows['PG-MYREG']['currency'], $rows['PG-MYREG']['amount_foreign']]);
    }
}
