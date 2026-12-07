<?php

namespace Tests\Feature\Services\Voucher;

use App\Models\AdminUser;
use App\Models\BudgetEnvelope;
use App\Models\BudgetEnvelopePosting;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\PlatformSettings;
use App\Models\Voucher;
use App\Services\Accounting\BudgetEnvelopeService;
use App\Services\Accounting\EnvelopePostingType;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\PaymentStatus;
use App\Services\Voucher\InvalidVoucherException;
use App\Services\Voucher\MarketingVoucherCost;
use App\Services\Voucher\VoucherService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * ADR-153: a marketing (admin-issued) voucher is charged to an envelope at
 * issue, and its unspent part comes back — to the envelope that was
 * charged and to the platform ledger — on revoke, on expiry and on a
 * restore after expiry, exactly once each.
 */
class MarketingVoucherCostTest extends TestCase
{
    use RefreshDatabase;

    private AdminUser $admin;

    private BudgetEnvelope $marketing;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::create(2026, 12, 10, 12, 0, 0, 'Asia/Kuala_Lumpur'));
        $this->admin = AdminUser::factory()->superAdmin()->create();
        $this->marketing = BudgetEnvelope::query()->firstOrCreate(['name' => 'Marketing Budget']);
        PlatformSettings::current()->update(['marketing_voucher_envelope_id' => $this->marketing->id]);
    }

    private function issue(int $amount = 4300, ?string $expiresAt = '2027-03-09', ?Order $forOrder = null): Voucher
    {
        return app(VoucherService::class)->issue('buyer@example.com', $amount, 'Room UC', $expiresAt, $this->admin->id, null, $this->primaryAffiliate()->id, $forOrder?->id);
    }

    private function order(array $overrides = []): Order
    {
        return Order::query()->create(array_merge([
            'placed_via' => 'storefront', 'affiliate_id' => $this->primaryAffiliate()->id, 'order_number' => 'PG-'.strtoupper(uniqid()),
            'customer_email' => 'buyer@example.com', 'customer_phone' => '60123456789', 'player_id' => '123456',
            'cost_price' => 3700, 'standard_selling_price' => 4252, 'selling_price' => 4252, 'transaction_fee' => 0, 'final_amount' => 0,
            'voucher_discount' => 4252, 'platform_profit' => 552, 'affiliate_profit' => 0, 'paid_at' => now(),
            'payment_status' => PaymentStatus::Paid->value, 'delivery_status' => DeliveryStatus::Processing->value,
        ], $overrides));
    }

    private function spend(Voucher $voucher, int $amount): Order
    {
        $order = $this->order(['voucher_discount' => $amount]);
        app(VoucherService::class)->redeem($voucher->id, $order->id, $amount, 'buyer@example.com', null, $this->primaryAffiliate()->id);

        return $order;
    }

    /** @return array{envelope: int, ledger: int} what the voucher (and its merge sources) moved in each book */
    private function moved(Voucher ...$vouchers): array
    {
        $ids = collect($vouchers)->pluck('id');

        return [
            'envelope' => (int) BudgetEnvelopePosting::query()->whereIn('voucher_id', $ids)->sum('amount_sen'),
            'ledger' => (int) LedgerEntry::query()->where('reference_type', 'voucher')->whereIn('reference_id', $ids)
                ->whereIn('type', ['voucher_issued', 'voucher_returned'])->sum('amount'),
        ];
    }

    public function test_issuing_charges_the_face_to_the_marketing_envelope_dated_the_day_it_was_issued(): void
    {
        $voucher = $this->issue();

        $posting = BudgetEnvelopePosting::query()->where('voucher_id', $voucher->id)->sole();
        $this->assertSame(EnvelopePostingType::MarketingVoucher, $posting->type);
        $this->assertSame(-4300, $posting->amount_sen);
        $this->assertSame('2026-12-10', $posting->transaction_date->toDateString());
        $this->assertSame($this->marketing->id, $posting->lines->sole()->budget_envelope_id);
        $this->assertSame(-4300, $this->marketing->balanceSen());
        $this->assertSame(['envelope' => -4300, 'ledger' => -4300], $this->moved($voucher));
    }

    public function test_issuing_is_refused_while_no_envelope_is_set_and_nothing_is_written(): void
    {
        PlatformSettings::current()->update(['marketing_voucher_envelope_id' => null]);

        try {
            $this->issue();
            $this->fail('Expected the issue to be refused.');
        } catch (ValidationException) {
        }

        $this->assertSame(0, Voucher::query()->count());
        $this->assertSame(0, LedgerEntry::query()->count());
    }

    public function test_a_voucher_issued_for_an_order_charges_no_envelope(): void
    {
        $this->issue(1000, null, $this->order(['delivery_status' => DeliveryStatus::Failed->value]));

        $this->assertSame(0, BudgetEnvelopePosting::query()->count());
    }

    public function test_revoking_returns_the_unspent_part_once_to_both_books(): void
    {
        $voucher = $this->issue();
        $order = $this->spend($voucher, 4252);
        app(VoucherService::class)->commit($order->id);

        app(VoucherService::class)->revoke($voucher->fresh(), $this->admin->id, 'Campaign over');

        $return = BudgetEnvelopePosting::query()->where('voucher_id', $voucher->id)->where('amount_sen', '>', 0)->sole();
        $this->assertSame(48, $return->amount_sen);
        $this->assertSame(['envelope' => -4252, 'ledger' => -4252], $this->moved($voucher));

        // A second close-out (the sweep, a retry) writes nothing.
        app(MarketingVoucherCost::class)->closeOut($voucher->fresh(), null, $this->admin->id);
        $this->assertSame(['envelope' => -4252, 'ledger' => -4252], $this->moved($voucher));
    }

    public function test_an_expired_voucher_cannot_be_revoked(): void
    {
        $voucher = $this->issue(expiresAt: '2026-12-11');
        $this->travelTo(Carbon::create(2026, 12, 12, 9, 0, 0, 'Asia/Kuala_Lumpur'));

        $this->expectException(ValidationException::class);
        app(VoucherService::class)->revoke($voucher->fresh(), $this->admin->id, 'Too late');
    }

    public function test_the_sweep_returns_the_balance_at_expiry_dated_the_expiry_day_and_runs_once(): void
    {
        $voucher = $this->issue(expiresAt: '2026-12-31');
        app(VoucherService::class)->commit($this->spend($voucher, 1000)->id);

        $this->travelTo(Carbon::create(2026, 12, 31, 23, 0, 0, 'Asia/Kuala_Lumpur'));
        $this->assertSame(0, app(MarketingVoucherCost::class)->sweepExpired());

        $this->travelTo(Carbon::create(2027, 1, 1, 0, 5, 0, 'Asia/Kuala_Lumpur'));
        $this->assertSame(1, app(MarketingVoucherCost::class)->sweepExpired());
        $this->assertSame(0, app(MarketingVoucherCost::class)->sweepExpired());

        $return = BudgetEnvelopePosting::query()->where('voucher_id', $voucher->id)->where('amount_sen', '>', 0)->sole();
        $this->assertSame(3300, $return->amount_sen);
        $this->assertSame('2026-12-31', $return->transaction_date->toDateString());
        $this->assertSame(['envelope' => -1000, 'ledger' => -1000], $this->moved($voucher));
    }

    public function test_a_fully_spent_voucher_returns_nothing_on_expiry(): void
    {
        $voucher = $this->issue(4252, '2026-12-11');
        app(VoucherService::class)->commit($this->spend($voucher, 4252)->id);
        $this->travelTo(Carbon::create(2026, 12, 12, 9, 0, 0, 'Asia/Kuala_Lumpur'));

        app(MarketingVoucherCost::class)->sweepExpired();

        $this->assertSame(1, BudgetEnvelopePosting::query()->where('voucher_id', $voucher->id)->count());
    }

    public function test_the_return_goes_to_the_envelope_that_was_charged_even_after_the_setting_changes(): void
    {
        $voucher = $this->issue();
        $other = BudgetEnvelope::query()->create(['name' => 'Operations']);
        PlatformSettings::current()->update(['marketing_voucher_envelope_id' => $other->id]);

        app(VoucherService::class)->revoke($voucher->fresh(), $this->admin->id, 'Moved budget');

        $this->assertSame(0, $this->marketing->balanceSen());
        $this->assertSame(0, $other->balanceSen());
    }

    public function test_a_restore_after_expiry_returns_the_restored_amount(): void
    {
        $voucher = $this->issue(expiresAt: '2026-12-11');
        $order = $this->spend($voucher, 2000);
        $this->travelTo(Carbon::create(2026, 12, 12, 9, 0, 0, 'Asia/Kuala_Lumpur'));
        app(MarketingVoucherCost::class)->sweepExpired();

        app(VoucherService::class)->restore($order->id);
        app(VoucherService::class)->restore($order->id);

        // Charged 4300, back 2300 at expiry, back 2000 on the restore: nothing was spent.
        $this->assertSame(['envelope' => 0, 'ledger' => 0], $this->moved($voucher));
    }

    public function test_a_restore_before_expiry_returns_nothing_until_the_voucher_closes(): void
    {
        $voucher = $this->issue(expiresAt: '2026-12-11');
        $order = $this->spend($voucher, 2000);
        app(VoucherService::class)->restore($order->id);

        $this->assertSame(['envelope' => -4300, 'ledger' => -4300], $this->moved($voucher));

        $this->travelTo(Carbon::create(2026, 12, 12, 9, 0, 0, 'Asia/Kuala_Lumpur'));
        app(MarketingVoucherCost::class)->sweepExpired();
        $this->assertSame(['envelope' => 0, 'ledger' => 0], $this->moved($voucher));
    }

    public function test_a_merge_target_returns_to_its_sources_envelope_and_both_books_agree_per_lineage(): void
    {
        $a = $this->issue(1000);
        $b = $this->issue(2000);
        app(VoucherService::class)->commit($this->spend($a, 400)->id);
        PlatformSettings::current()->update(['marketing_voucher_envelope_id' => BudgetEnvelope::query()->create(['name' => 'Other'])->id]);

        $target = app(VoucherService::class)->merge([$a->id, $b->id], 'One code', $this->admin->id, '2027-03-01');
        $this->assertTrue($target->isMarketing());
        $this->assertSame(0, BudgetEnvelopePosting::query()->where('voucher_id', $target->id)->count());

        app(VoucherService::class)->revoke($target->fresh(), $this->admin->id, 'Ended');

        $this->assertSame(-400, $this->marketing->balanceSen());
        $this->assertSame(['envelope' => -400, 'ledger' => -400], $this->moved($a, $b, $target));
    }

    public function test_a_merge_across_charge_envelopes_is_refused(): void
    {
        $a = $this->issue(1000);
        PlatformSettings::current()->update(['marketing_voucher_envelope_id' => BudgetEnvelope::query()->create(['name' => 'Other'])->id]);
        $b = $this->issue(2000);

        $this->expectException(InvalidVoucherException::class);
        app(VoucherService::class)->merge([$a->id, $b->id], 'One code', $this->admin->id, '2027-03-01');
    }

    public function test_a_marketing_voucher_cannot_be_merged_with_a_gift_voucher_from_an_order(): void
    {
        $marketing = $this->issue(1000);
        $sandbox = $this->issue(1000, null, $this->order(['is_test' => true, 'delivery_status' => DeliveryStatus::Failed->value]));
        $this->assertSame(Voucher::SOURCE_GIFT, $sandbox->source);

        $this->expectException(InvalidVoucherException::class);
        app(VoucherService::class)->merge([$marketing->id, $sandbox->id], 'One code', $this->admin->id, '2027-03-01');
    }

    public function test_a_marketing_posting_cannot_be_voided(): void
    {
        $voucher = $this->issue();

        $this->expectException(ValidationException::class);
        app(BudgetEnvelopeService::class)->void(BudgetEnvelopePosting::query()->where('voucher_id', $voucher->id)->sole(), 'Mistake', $this->admin->id);
    }

    public function test_a_marketing_posting_cannot_be_written_by_hand(): void
    {
        $this->expectException(ValidationException::class);
        app(BudgetEnvelopeService::class)->post(EnvelopePostingType::MarketingVoucher, [['budget_envelope_id' => $this->marketing->id, 'amount_sen' => -100]], '2026-12-10', 'By hand', $this->admin->id);
    }
}
