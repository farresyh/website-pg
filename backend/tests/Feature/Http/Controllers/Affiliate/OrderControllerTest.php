<?php

namespace Tests\Feature\Http\Controllers\Affiliate;

use App\Models\Affiliate;
use App\Models\AffiliateUser;
use App\Models\Order;
use App\Models\Voucher;
use App\Models\VoucherRedemption;
use App\Services\Ledger\LedgerService;
use App\Services\Order\DeliveryStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_affiliate_sees_issued_and_restored_voucher_compensation_on_own_orders(): void
    {
        $affiliate = $this->primaryAffiliate();
        $other = Affiliate::query()->create([
            'business_name' => 'Other Brand', 'markup_pct' => 0, 'status' => 'active',
        ]);
        $user = AffiliateUser::query()->create([
            'owner_type' => 'affiliate', 'owner_id' => $affiliate->id,
            'name' => 'Owner', 'email' => 'owner@affiliate.test',
            'password' => 'password', 'is_active' => true,
        ]);
        $token = $user->createToken('affiliate')->plainTextToken;

        $issuedOrder = Order::factory()->forAffiliate($affiliate)->create([
            'delivery_status' => DeliveryStatus::Failed,
        ]);
        Voucher::query()->create([
            'order_id' => $issuedOrder->id, 'affiliate_id' => $affiliate->id,
            'code' => 'PG-ISSUED-TEST', 'customer_email' => $issuedOrder->customer_email,
            'amount' => 500, 'remaining' => 500, 'status' => 'active', 'reason' => 'Delivery failed',
        ]);

        $restoredOrder = Order::factory()->forAffiliate($affiliate)->create([
            'delivery_status' => DeliveryStatus::Failed,
        ]);
        $usedVoucher = Voucher::query()->create([
            'affiliate_id' => $affiliate->id, 'code' => 'PG-USED-TEST',
            'customer_email' => $restoredOrder->customer_email,
            'amount' => 500, 'remaining' => 500, 'status' => 'active', 'reason' => 'Original credit',
        ]);
        VoucherRedemption::query()->create([
            'voucher_id' => $usedVoucher->id, 'order_id' => $restoredOrder->id,
            'amount' => 500, 'status' => 'restored',
        ]);
        Order::factory()->forAffiliate($other)->create();

        $list = $this->withToken($token)->getJson('/api/affiliate/orders');
        $list->assertOk()->assertJsonCount(2, 'data');
        $byNumber = collect($list->json('data'))->keyBy('order_number');
        $this->assertTrue($byNumber[$issuedOrder->order_number]['has_compensation_voucher']);
        $this->assertFalse($byNumber[$issuedOrder->order_number]['has_voucher_restored']);
        $this->assertFalse($byNumber[$restoredOrder->order_number]['has_compensation_voucher']);
        $this->assertTrue($byNumber[$restoredOrder->order_number]['has_voucher_restored']);

        $this->withToken($token)->getJson("/api/affiliate/orders/{$restoredOrder->order_number}")
            ->assertOk()
            ->assertJsonPath('delivery_status', 'failed')
            ->assertJsonPath('has_voucher_restored', true);
    }

    /**
     * ADR-108 2026-10-04 addendum — "Your margin" is what the affiliate was
     * actually credited, never the expected column: a failed order earned
     * nothing, a delivered one its ledger credit.
     */
    /** ADR-092 2026-11-26 addendum: the Processing tab is Processing + Pending (DeliveryStatus::inProgress()). */
    public function test_processing_filter_includes_pending_at_supplier(): void
    {
        $affiliate = $this->primaryAffiliate();
        $user = AffiliateUser::query()->create([
            'owner_type' => 'affiliate', 'owner_id' => $affiliate->id,
            'name' => 'Owner', 'email' => 'owner@affiliate.test',
            'password' => 'password', 'is_active' => true,
        ]);
        $token = $user->createToken('affiliate')->plainTextToken;
        $processing = Order::factory()->forAffiliate($affiliate)->create(['delivery_status' => DeliveryStatus::Processing]);
        $pending = Order::factory()->forAffiliate($affiliate)->create(['delivery_status' => DeliveryStatus::Pending]);
        Order::factory()->forAffiliate($affiliate)->delivered()->create();

        $numbers = collect($this->withToken($token)->getJson('/api/affiliate/orders?delivery_status=processing')->assertOk()->json('data'))
            ->pluck('order_number')->sort()->values()->all();

        $this->assertSame(collect([$processing->order_number, $pending->order_number])->sort()->values()->all(), $numbers);
    }

    public function test_your_margin_is_the_earned_affiliate_profit(): void
    {
        $affiliate = $this->primaryAffiliate();
        $user = AffiliateUser::query()->create([
            'owner_type' => 'affiliate', 'owner_id' => $affiliate->id,
            'name' => 'Owner', 'email' => 'owner@affiliate.test',
            'password' => 'password', 'is_active' => true,
        ]);
        $token = $user->createToken('affiliate')->plainTextToken;
        $failed = Order::factory()->forAffiliate($affiliate)->create(['delivery_status' => DeliveryStatus::Failed, 'affiliate_profit' => 500]);
        $delivered = Order::factory()->forAffiliate($affiliate)->delivered()->create(['affiliate_profit' => 300]);
        app(LedgerService::class)->creditOrderProfit($delivered);

        $byNumber = collect($this->withToken($token)->getJson('/api/affiliate/orders')->assertOk()->json('data'))->keyBy('order_number');
        $this->assertNull($byNumber[$failed->order_number]['affiliate_profit']);
        $this->assertSame(300, $byNumber[$delivered->order_number]['affiliate_profit']);

        $this->withToken($token)->getJson("/api/affiliate/orders/{$failed->order_number}")
            ->assertOk()
            ->assertJsonPath('affiliate_profit', null);
    }

    /** Item 229: an owned brand with a portal login may sell abroad; its portal shows what the customer paid. */
    public function test_a_foreign_order_shows_what_its_customer_paid(): void
    {
        $affiliate = $this->primaryAffiliate();
        $token = AffiliateUser::query()->create([
            'owner_type' => 'affiliate', 'owner_id' => $affiliate->id,
            'name' => 'Owner', 'email' => 'owner@affiliate.test', 'password' => 'password', 'is_active' => true,
        ])->createToken('affiliate')->plainTextToken;
        $order = Order::factory()->forAffiliate($affiliate)->create(['region' => 'PH', 'currency' => 'PHP', 'final_amount' => 700,
            'charge_amount_minor' => 10700, 'charge_selling_minor' => 10000, 'charge_fee_minor' => 700, 'charge_promo_minor' => 0, 'charge_voucher_minor' => 0]);

        $this->assertSame('₱107.00', $this->withToken($token)->getJson('/api/affiliate/orders')->json('data.0.charge.final'));
        $this->withToken($token)->getJson("/api/affiliate/orders/{$order->order_number}")
            ->assertOk()->assertJsonPath('final_amount', 700)->assertJsonPath('charge.fee', '₱7.00');
    }
}
