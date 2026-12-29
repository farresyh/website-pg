<?php

namespace Tests\Feature\Http\Controllers\Admin;

use App\Models\AccountingPeriodClose;
use App\Models\AdminUser;
use App\Models\GatewayPayout;
use App\Models\PaymentSettlement;
use App\Services\Accounting\MonthCloseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** ADR-022 2026-12-10 addendum: Accept with a note, its undo, and the month close waiting for both decisions 4a and 4b. */
class GatewayPayoutControllerTest extends TestCase
{
    use RefreshDatabase;

    private function admin(string $role = 'super_admin'): AdminUser
    {
        $admin = AdminUser::factory()->create(['role' => $role]);
        Sanctum::actingAs($admin);

        return $admin;
    }

    private function settlement(string $status = 'variance', string $date = '2026-11-20'): PaymentSettlement
    {
        return PaymentSettlement::query()->create([
            'gateway' => 'hitpay', 'date_from' => $date, 'date_to' => $date, 'status' => $status,
            'matched_gross_sen' => 1000, 'matched_fee_sen' => 19, 'matched_net_sen' => 981,
            'file_gross_sen' => 1000, 'file_fee_sen' => 19, 'file_net_sen' => 1066, 'adjustment_sen' => 85,
            'original_filename' => 'hitpay-payout-x.json',
        ]);
    }

    public function test_a_variance_is_accepted_with_a_note_and_undone_with_a_reason(): void
    {
        $admin = $this->admin();
        $settlement = $this->settlement();

        $this->postJson("/api/accounting/settlements/{$settlement->id}/accept", ['note' => ''])->assertStatus(422);
        $this->postJson("/api/accounting/settlements/{$settlement->id}/accept", ['note' => 'First five fees waived by HitPay'])->assertOk();
        $this->assertSame(['accepted', $admin->id, 'First five fees waived by HitPay'], [$settlement->fresh()->status, $settlement->fresh()->accepted_by, $settlement->fresh()->accept_note]);

        $this->postJson("/api/accounting/settlements/{$settlement->id}/undo-accept", ['reason' => 'Wrong payout'])->assertOk();
        $this->assertSame('variance', $settlement->fresh()->status);
        $this->assertStringContainsString('First five fees waived', $settlement->fresh()->accept_note);
    }

    /** 3b-2: the detail page hides the upload-only "attach original" block for a synced payout. */
    public function test_a_settlement_says_whether_it_was_uploaded_or_synced(): void
    {
        $this->admin();

        $this->getJson("/api/accounting/settlements/{$this->settlement()->id}")->assertOk()->assertJsonPath('settlement_source', 'sync');
        $chip = $this->settlement();
        $chip->update(['gateway' => 'chip']);
        $this->getJson("/api/accounting/settlements/{$chip->id}")->assertOk()->assertJsonPath('settlement_source', 'upload');
    }

    public function test_only_a_variance_can_be_accepted(): void
    {
        $this->admin();
        $settlement = $this->settlement('matched');

        $this->postJson("/api/accounting/settlements/{$settlement->id}/accept", ['note' => 'nothing to accept'])->assertStatus(422);
    }

    public function test_an_ordinary_admin_cannot_reach_it(): void
    {
        $this->admin('admin');
        $settlement = $this->settlement();

        $this->postJson("/api/accounting/settlements/{$settlement->id}/accept", ['note' => 'not mine'])->assertForbidden();
    }

    /** ADR-022 2026-12-29 addendum, decision 1: the Accept belongs to the last month, so a closed first month does not trap it. */
    public function test_a_settlement_across_a_closed_month_end_is_accepted_until_its_last_month_closes(): void
    {
        $admin = $this->admin();
        $settlement = $this->settlement('variance', '2026-11-30');
        $settlement->update(['date_to' => '2026-12-02']);
        $close = fn (string $month) => AccountingPeriodClose::query()->create([
            'period_month' => $month, 'operating_profit_sen' => 0, 'prior_adjustment_sen' => 0, 'allocated_sen' => 0,
            'profit_lines' => [], 'cash_balances' => [], 'equation' => [], 'gap_sen' => 0, 'closed_by' => $admin->id,
        ]);

        $close('2026-11-01');
        $this->postJson("/api/accounting/settlements/{$settlement->id}/accept", ['note' => 'Fee rounding'])->assertOk();
        $this->postJson("/api/accounting/settlements/{$settlement->id}/undo-accept", ['reason' => 'Look again'])->assertOk();
        $this->postJson("/api/accounting/settlements/{$settlement->id}/accept", ['note' => 'Fee rounding'])->assertOk();

        $close('2026-12-01');
        $this->postJson("/api/accounting/settlements/{$settlement->id}/undo-accept", ['reason' => 'Too late'])->assertStatus(422)->assertJsonValidationErrors('reason');
        $settlement->update(['status' => 'variance']);
        $this->postJson("/api/accounting/settlements/{$settlement->id}/accept", ['note' => 'Too late'])->assertStatus(422)->assertJsonValidationErrors('note');
    }

    /** Same addendum: the first month still waits for the Accept, so nothing closes over an unreviewed row. */
    public function test_the_first_month_still_waits_for_a_settlement_that_runs_into_the_next(): void
    {
        Carbon::setTestNow('2026-10-05 10:00:00');
        $this->admin();
        $this->settlement('variance', '2026-09-30')->update(['date_to' => '2026-10-02']);

        $this->assertStringContainsString('Accept, with a note', (string) app(MonthCloseService::class)->preview(2026, 9)['blocked_reason']);
        Carbon::setTestNow();
    }

    /** September, the first month a close can take, so no earlier close is needed. */
    public function test_the_month_close_waits_for_an_unrecorded_payout_and_an_unaccepted_variance(): void
    {
        Carbon::setTestNow('2026-10-05 10:00:00');
        config(['services.hitpay.api_key' => 'test-key']);
        $this->admin();
        GatewayPayout::query()->create([
            'gateway' => 'hitpay', 'external_id' => 'p-boundary', 'currency' => 'MYR', 'amount_sen' => 981, 'status' => 'request_pending',
            'arrival_date' => '2026-10-01', 'gateway_created_at' => Carbon::parse('2026-09-30T09:30:00+08:00'),
        ]);
        $this->settlement('variance', '2026-09-20');

        $preview = app(MonthCloseService::class)->preview(2026, 9);
        $this->assertStringContainsString('not recorded yet', (string) $preview['blocked_reason']);
        $this->assertTrue($preview['payouts_to_record'][0]['needs_bank_date']);

        GatewayPayout::query()->update(['payment_settlement_id' => PaymentSettlement::query()->value('id')]);
        $this->assertStringContainsString('Accept, with a note', (string) app(MonthCloseService::class)->preview(2026, 9)['blocked_reason']);

        PaymentSettlement::query()->update(['status' => 'accepted']);
        $this->assertStringNotContainsString('Accept, with a note', (string) app(MonthCloseService::class)->preview(2026, 9)['blocked_reason']);
        Carbon::setTestNow();
    }
}
