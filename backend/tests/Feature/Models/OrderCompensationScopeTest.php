<?php

namespace Tests\Feature\Models;

use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\Voucher;
use App\Models\VoucherRedemption;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\PaymentStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\AdminOrderControllerFixtures;
use Tests\TestCase;

/**
 * ADR-124 2026-10-18 addendum, decision 5: `Order::scopeCompensated()` is
 * the query mirror of `isAlreadyCompensated()`. One order per way of being
 * (or nearly being) compensated; the scope and the method must agree on
 * every one, so the two can't drift.
 */
class OrderCompensationScopeTest extends TestCase
{
    use AdminOrderControllerFixtures;
    use RefreshDatabase;

    public function test_the_compensated_scope_agrees_with_is_already_compensated(): void
    {
        $failed = ['payment_status' => PaymentStatus::Paid->value, 'delivery_status' => DeliveryStatus::Failed->value];

        $plain = $this->order($failed);

        $voucherIssued = $this->order($failed);
        Voucher::query()->create(['order_id' => $voucherIssued->id, 'affiliate_id' => $voucherIssued->affiliate_id, 'code' => 'VC-ISSUED', 'customer_email' => 'a@example.com', 'amount' => 1000, 'remaining' => 1000, 'status' => 'active', 'reason' => 'failed']);

        $paidWith = Voucher::query()->create(['affiliate_id' => $plain->affiliate_id, 'code' => 'VC-PAIDWITH', 'customer_email' => 'a@example.com', 'amount' => 500, 'remaining' => 0, 'status' => 'active', 'reason' => 'admin']);
        $restored = $this->order($failed);
        VoucherRedemption::query()->create(['voucher_id' => $paidWith->id, 'order_id' => $restored->id, 'amount' => 500, 'status' => 'restored']);
        $reserved = $this->order($failed);
        VoucherRedemption::query()->create(['voucher_id' => $paidWith->id, 'order_id' => $reserved->id, 'amount' => 500, 'status' => 'reserved']);

        $reseller = $this->walletReseller();
        $refunded = $this->order($failed + ['wallet_reseller_id' => $reseller->id]);
        $this->walletRefund($reseller->id, $refunded->id);
        // A refund booked to a different wallet does not compensate this order.
        $other = $this->walletReseller();
        $wrongWallet = $this->order($failed + ['wallet_reseller_id' => $reseller->id]);
        $this->walletRefund($other->id, $wrongWallet->id);

        $all = collect([$plain, $voucherIssued, $restored, $reserved, $refunded, $wrongWallet]);
        $byMethod = $all->filter(fn (Order $o) => $o->fresh()->isAlreadyCompensated())->pluck('id')->sort()->values()->all();
        $byScope = Order::query()->compensated()->pluck('id')->sort()->values()->all();

        $this->assertSame([$voucherIssued->id, $restored->id, $refunded->id], $byMethod);
        $this->assertSame($byMethod, $byScope);
    }

    public function test_closed_is_delivered_or_compensated(): void
    {
        $delivered = $this->order(['payment_status' => PaymentStatus::Paid->value, 'delivery_status' => DeliveryStatus::Delivered->value]);
        $open = $this->order(['payment_status' => PaymentStatus::Paid->value, 'delivery_status' => DeliveryStatus::Failed->value]);
        $compensated = $this->order(['payment_status' => PaymentStatus::Paid->value, 'delivery_status' => DeliveryStatus::Failed->value]);
        Voucher::query()->create(['order_id' => $compensated->id, 'affiliate_id' => $compensated->affiliate_id, 'code' => 'VC-CLOSED', 'customer_email' => 'a@example.com', 'amount' => 1000, 'remaining' => 1000, 'status' => 'active', 'reason' => 'failed']);

        $this->assertEqualsCanonicalizing([$delivered->id, $compensated->id], Order::query()->closed()->pluck('id')->all());
        $this->assertNotContains($open->id, Order::query()->closed()->pluck('id')->all());
    }

    /**
     * ADR-102 2026-11-25 addendum, decision 3: `scopeRealised()` is the
     * query mirror of `isRealised()`.
     */
    public function test_the_realised_scope_agrees_with_is_realised(): void
    {
        $partial = ['payment_status' => PaymentStatus::Paid->value, 'delivery_status' => DeliveryStatus::PartiallyDelivered->value];

        $delivered = $this->order(['payment_status' => PaymentStatus::Paid->value, 'delivery_status' => DeliveryStatus::Delivered->value]);
        $openPartial = $this->order($partial);
        $voucherPartial = $this->order($partial);
        Voucher::query()->create(['order_id' => $voucherPartial->id, 'affiliate_id' => $voucherPartial->affiliate_id, 'code' => 'VC-PARTIAL', 'customer_email' => 'a@example.com', 'amount' => 400, 'remaining' => 400, 'status' => 'active', 'reason' => 'failed']);
        $reseller = $this->walletReseller();
        $refundedPartial = $this->order($partial + ['wallet_reseller_id' => $reseller->id]);
        $this->walletRefund($reseller->id, $refundedPartial->id);
        $wrongWalletPartial = $this->order($partial + ['wallet_reseller_id' => $reseller->id]);
        $this->walletRefund($this->walletReseller()->id, $wrongWalletPartial->id);
        $compensatedFailed = $this->order(['payment_status' => PaymentStatus::Paid->value, 'delivery_status' => DeliveryStatus::Failed->value]);
        Voucher::query()->create(['order_id' => $compensatedFailed->id, 'affiliate_id' => $compensatedFailed->affiliate_id, 'code' => 'VC-FAILED', 'customer_email' => 'a@example.com', 'amount' => 1000, 'remaining' => 1000, 'status' => 'active', 'reason' => 'failed']);

        $all = collect([$delivered, $openPartial, $voucherPartial, $refundedPartial, $wrongWalletPartial, $compensatedFailed]);
        $byMethod = $all->filter(fn (Order $o) => $o->fresh()->isRealised())->pluck('id')->sort()->values()->all();
        $byScope = Order::query()->realised()->pluck('id')->sort()->values()->all();

        $this->assertSame([$delivered->id, $voucherPartial->id, $refundedPartial->id], $byMethod);
        $this->assertSame($byMethod, $byScope);
    }

    /**
     * ADR-102 2026-11-25 addendum, decision 2: compensation amounts read
     * what the caller eager-loaded, the sum of every refund entry, only
     * the order's own wallet, and a non-wallet order costs no query.
     */
    public function test_compensation_amounts_read_eager_loaded_relations(): void
    {
        $failed = ['payment_status' => PaymentStatus::Paid->value, 'delivery_status' => DeliveryStatus::Failed->value];
        $reseller = $this->walletReseller();

        $refunded = $this->order($failed + ['wallet_reseller_id' => $reseller->id]);
        $this->walletRefund($reseller->id, $refunded->id);
        // A reasoned correction is a second entry outside the dedupe key: the amount is their sum.
        LedgerEntry::query()->create(['owner_type' => LedgerOwnerType::ResellerWallet->value, 'owner_id' => $reseller->id, 'type' => 'wallet_refund', 'amount' => 200, 'reference_type' => 'order', 'reference_id' => $refunded->id, 'reason' => 'correction']);
        $wrongWallet = $this->order($failed + ['wallet_reseller_id' => $reseller->id]);
        $this->walletRefund($this->walletReseller()->id, $wrongWallet->id);
        $voucherIssued = $this->order($failed);
        Voucher::query()->create(['order_id' => $voucherIssued->id, 'affiliate_id' => $voucherIssued->affiliate_id, 'code' => 'VC-AMOUNT', 'customer_email' => 'a@example.com', 'amount' => 700, 'remaining' => 700, 'status' => 'active', 'reason' => 'failed']);
        $plain = $this->order($failed);

        $expected = [$refunded->id => 1300, $wrongWallet->id => 0, $voucherIssued->id => 700, $plain->id => 0];

        $lazy = Order::query()->whereKey(array_keys($expected))->get();
        $this->assertSame($expected, $lazy->mapWithKeys(fn (Order $o) => [$o->id => $o->cashCompensationSen()])->all());
        $this->assertSame(1100, $lazy->find($refunded->id)->walletRefundLedgerEntry()->amount); // the display entry: the first

        $loaded = Order::query()->whereKey(array_keys($expected))->with(['voucher', 'voucherRedemption', 'walletRefunds'])->get();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $amounts = $loaded->mapWithKeys(fn (Order $o) => [$o->id => $o->cashCompensationSen()])->all();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame($expected, $amounts);
        $this->assertSame(0, $queries);

        DB::flushQueryLog();
        DB::enableQueryLog();
        Order::query()->find($plain->id)->cashCompensationSen();
        $plainQueries = count(DB::getQueryLog());
        DB::disableQueryLog();
        // The find itself and the voucher lookup; no wallet-refund query for a non-wallet order.
        $this->assertSame(2, $plainQueries);
    }

    private function walletRefund(int $resellerId, int $orderId): void
    {
        LedgerEntry::query()->create([
            'owner_type' => LedgerOwnerType::ResellerWallet->value, 'owner_id' => $resellerId,
            'type' => 'wallet_refund', 'amount' => 1100, 'reference_type' => 'order', 'reference_id' => $orderId,
        ]);
    }
}
