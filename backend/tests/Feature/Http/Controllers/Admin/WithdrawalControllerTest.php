<?php

namespace Tests\Feature\Http\Controllers\Admin;

use App\Models\AccountingPeriodClose;
use App\Models\AdminUser;
use App\Models\Affiliate;
use App\Models\Withdrawal;
use App\Services\Ledger\LedgerService;
use App\Services\Withdrawal\WithdrawalStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WithdrawalControllerTest extends TestCase
{
    use RefreshDatabase;

    private function fundPlatformLedger(int $amountSen): void
    {
        app(LedgerService::class)->openAccount('platform', null);
        app(LedgerService::class)->credit('platform', null, $amountSen, 'adjustment');
    }

    /**
     * ADR-083 2026-10-10 addendum, decision 17: the platform owner no longer
     * withdraws here. Money leaving to a director is an Envelope Ledger
     * repayment or dividend; this screen only reviews affiliate requests.
     */
    public function test_the_platform_owner_can_no_longer_request_a_withdrawal(): void
    {
        $this->fundPlatformLedger(50_000);
        $this->actingAsSteppedUp(AdminUser::factory()->create(['role' => 'admin']));

        $this->postJson('/api/withdrawals', ['amount' => 10_000])->assertMethodNotAllowed();
        $this->assertDatabaseCount('withdrawals', 0);
    }

    public function test_index_returns_stats_without_a_platform_balance(): void
    {
        $admin = AdminUser::factory()->create(['role' => 'admin']);
        Withdrawal::query()->create([
            'owner_type' => 'affiliate', 'owner_id' => 1, 'amount' => 5_000,
            'bank_name' => 'Maybank', 'bank_account_no' => '111', 'bank_account_holder' => 'Acme',
            'status' => WithdrawalStatus::Pending,
        ]);
        $this->actingAsSteppedUp($admin);

        $response = $this->getJson('/api/withdrawals');

        $response->assertOk();
        $response->assertJsonMissingPath('available_balance');
        $response->assertJsonPath('stats.pending.count', 1);
        $response->assertJsonPath('stats.pending.total', 5_000);
    }

    public function test_below_threshold_the_same_admin_can_request_and_approve(): void
    {
        $this->fundPlatformLedger(50_000);
        $admin = AdminUser::factory()->create(['role' => 'admin']);
        $this->actingAsSteppedUp($admin);

        $withdrawal = Withdrawal::query()->create([
            'owner_type' => 'platform',
            'amount' => 10_000,
            'bank_name' => 'Maybank',
            'bank_account_no' => '123',
            'bank_account_holder' => 'KRS',
            'status' => WithdrawalStatus::Pending,
            'requested_by' => $admin->id,
        ]);

        $response = $this->patchJson("/api/withdrawals/{$withdrawal->id}/approve");

        $response->assertOk();
        $response->assertJsonPath('status', 'approved');
        $this->assertSame(40_000, app(LedgerService::class)->balance('platform', null));
    }

    public function test_at_threshold_a_regular_admin_cannot_approve(): void
    {
        $this->fundPlatformLedger(500_000);
        $requester = AdminUser::factory()->create(['role' => 'admin']);
        $approver = AdminUser::factory()->create(['role' => 'admin']);

        $withdrawal = Withdrawal::query()->create([
            'owner_type' => 'platform',
            'amount' => 200_000, // == configured threshold
            'bank_name' => 'Maybank',
            'bank_account_no' => '123',
            'bank_account_holder' => 'KRS',
            'status' => WithdrawalStatus::Pending,
            'requested_by' => $requester->id,
        ]);

        $this->actingAsSteppedUp($approver);
        $response = $this->patchJson("/api/withdrawals/{$withdrawal->id}/approve");

        $response->assertUnprocessable();
    }

    public function test_at_threshold_the_same_super_admin_cannot_approve_their_own_request(): void
    {
        $this->fundPlatformLedger(500_000);
        $requester = AdminUser::factory()->superAdmin()->create();

        $withdrawal = Withdrawal::query()->create([
            'owner_type' => 'platform',
            'amount' => 200_000,
            'bank_name' => 'Maybank',
            'bank_account_no' => '123',
            'bank_account_holder' => 'KRS',
            'status' => WithdrawalStatus::Pending,
            'requested_by' => $requester->id,
        ]);

        $this->actingAsSteppedUp($requester);
        $response = $this->patchJson("/api/withdrawals/{$withdrawal->id}/approve");

        $response->assertUnprocessable();
    }

    public function test_at_threshold_a_different_super_admin_can_approve(): void
    {
        $this->fundPlatformLedger(500_000);
        $requester = AdminUser::factory()->superAdmin()->create();
        $approver = AdminUser::factory()->superAdmin()->create();

        $withdrawal = Withdrawal::query()->create([
            'owner_type' => 'platform',
            'amount' => 200_000,
            'bank_name' => 'Maybank',
            'bank_account_no' => '123',
            'bank_account_holder' => 'KRS',
            'status' => WithdrawalStatus::Pending,
            'requested_by' => $requester->id,
        ]);

        $this->actingAsSteppedUp($approver);
        $response = $this->patchJson("/api/withdrawals/{$withdrawal->id}/approve");

        $response->assertOk();
        $response->assertJsonPath('status', 'approved');
    }

    public function test_cannot_approve_a_non_pending_withdrawal(): void
    {
        $this->fundPlatformLedger(50_000);
        $admin = AdminUser::factory()->create(['role' => 'admin']);

        $withdrawal = Withdrawal::query()->create([
            'owner_type' => 'platform',
            'amount' => 10_000,
            'bank_name' => 'Maybank',
            'bank_account_no' => '123',
            'bank_account_holder' => 'KRS',
            'status' => WithdrawalStatus::Rejected,
            'requested_by' => $admin->id,
        ]);

        $this->actingAsSteppedUp($admin);
        $response = $this->patchJson("/api/withdrawals/{$withdrawal->id}/approve");

        $response->assertUnprocessable();
    }

    public function test_admin_can_reject_a_pending_withdrawal(): void
    {
        $this->fundPlatformLedger(50_000);
        $admin = AdminUser::factory()->create(['role' => 'admin']);

        $withdrawal = Withdrawal::query()->create([
            'owner_type' => 'platform',
            'amount' => 10_000,
            'bank_name' => 'Maybank',
            'bank_account_no' => '123',
            'bank_account_holder' => 'KRS',
            'status' => WithdrawalStatus::Pending,
            'requested_by' => $admin->id,
        ]);

        $this->actingAsSteppedUp($admin);
        $response = $this->patchJson("/api/withdrawals/{$withdrawal->id}/reject", ['admin_note' => 'Wrong bank details']);

        $response->assertOk();
        $response->assertJsonPath('status', 'rejected');
        $this->assertSame(50_000, app(LedgerService::class)->balance('platform', null));
    }

    public function test_cannot_reject_an_approved_withdrawal(): void
    {
        $this->fundPlatformLedger(50_000);
        $admin = AdminUser::factory()->create(['role' => 'admin']);

        $withdrawal = Withdrawal::query()->create([
            'owner_type' => 'platform',
            'amount' => 10_000,
            'bank_name' => 'Maybank',
            'bank_account_no' => '123',
            'bank_account_holder' => 'KRS',
            'status' => WithdrawalStatus::Approved,
            'requested_by' => $admin->id,
            'approved_by' => $admin->id,
        ]);

        $this->actingAsSteppedUp($admin);
        $response = $this->patchJson("/api/withdrawals/{$withdrawal->id}/reject");

        $response->assertUnprocessable();
    }

    private function approvedWithdrawal(AdminUser $admin, array $overrides = []): Withdrawal
    {
        return Withdrawal::query()->create(array_merge([
            'owner_type' => 'platform',
            'amount' => 10_000,
            'bank_name' => 'Maybank',
            'bank_account_no' => '123',
            'bank_account_holder' => 'KRS',
            'status' => WithdrawalStatus::Approved,
            'requested_by' => $admin->id,
            'approved_by' => $admin->id,
        ], $overrides));
    }

    private function complete(Withdrawal $withdrawal, array $overrides = []): TestResponse
    {
        return $this->post("/api/withdrawals/{$withdrawal->id}/complete", array_merge([
            'transferred_on' => now('Asia/Kuala_Lumpur')->toDateString(),
            'bank_reference' => 'MBB-778812',
            'proof' => UploadedFile::fake()->image('transfer.png'),
        ], $overrides), ['Accept' => 'application/json']);
    }

    /** ADR-083 2026-11-25 addendum, decision 7: money leaves only with its proof. */
    public function test_admin_can_complete_an_approved_withdrawal_with_its_proof(): void
    {
        Storage::fake(config('filesystems.accounting_disk'));
        $this->travelTo(now('Asia/Kuala_Lumpur')->startOfMonth()->addDays(14)->setTime(12, 0));
        $admin = AdminUser::factory()->create(['role' => 'admin']);
        $withdrawal = $this->approvedWithdrawal($admin);
        $sentOn = now('Asia/Kuala_Lumpur')->subDays(2)->toDateString();

        $this->actingAsSteppedUp($admin);
        $response = $this->complete($withdrawal, ['transferred_on' => $sentOn]);

        $response->assertOk();
        $response->assertJsonPath('status', 'completed');
        // The admin prints this as is: a plain Malaysia day, not a UTC instant.
        $response->assertJsonPath('transferred_on', $sentOn);
        $fresh = $withdrawal->fresh();
        $this->assertNotNull($fresh->processed_at);
        $this->assertSame($sentOn, $fresh->transferred_on->toDateString());
        $this->assertSame('MBB-778812', $fresh->bank_reference);
        $this->assertStringStartsWith('accounting/withdrawal-payouts/'.substr(str_replace('-', '/', $sentOn), 0, 7).'/', $fresh->proof_path);
        Storage::disk(config('filesystems.accounting_disk'))->assertExists($fresh->proof_path);
    }

    public function test_the_proof_the_transfer_date_and_the_bank_reference_are_required(): void
    {
        Storage::fake(config('filesystems.accounting_disk'));
        $admin = AdminUser::factory()->create(['role' => 'admin']);
        $withdrawal = $this->approvedWithdrawal($admin);
        $this->actingAsSteppedUp($admin);

        $this->post("/api/withdrawals/{$withdrawal->id}/complete", [], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['proof', 'transferred_on', 'bank_reference']);

        $this->assertSame(WithdrawalStatus::Approved, $withdrawal->fresh()->status);
    }

    public function test_the_transfer_date_must_be_today_or_earlier_this_month_in_an_open_month(): void
    {
        Storage::fake(config('filesystems.accounting_disk'));
        $this->travelTo(now('Asia/Kuala_Lumpur')->startOfMonth()->addDays(14)->setTime(12, 0));
        $admin = AdminUser::factory()->create(['role' => 'admin']);
        $withdrawal = $this->approvedWithdrawal($admin);
        $today = now('Asia/Kuala_Lumpur');
        $this->actingAsSteppedUp($admin);

        $this->complete($withdrawal, ['transferred_on' => $today->copy()->addDay()->toDateString()])->assertJsonValidationErrors('transferred_on');
        $this->complete($withdrawal, ['transferred_on' => $today->copy()->startOfMonth()->subDay()->toDateString()])->assertJsonValidationErrors('transferred_on');

        AccountingPeriodClose::query()->create([
            'period_month' => $today->copy()->startOfMonth()->toDateString(),
            'operating_profit_sen' => 0, 'prior_adjustment_sen' => 0, 'allocated_sen' => 0,
            'profit_lines' => [], 'cash_balances' => [], 'equation' => [], 'gap_sen' => 0,
            'closed_by' => $admin->id,
        ]);
        $this->complete($withdrawal)->assertJsonValidationErrors('transferred_on');

        $this->assertSame(WithdrawalStatus::Approved, $withdrawal->fresh()->status);
        $this->assertSame([], Storage::disk(config('filesystems.accounting_disk'))->allFiles());
    }

    public function test_cannot_complete_a_pending_withdrawal_and_keeps_no_file(): void
    {
        Storage::fake(config('filesystems.accounting_disk'));
        $admin = AdminUser::factory()->create(['role' => 'admin']);
        $withdrawal = $this->approvedWithdrawal($admin, ['status' => WithdrawalStatus::Pending, 'approved_by' => null]);

        $this->actingAsSteppedUp($admin);
        $this->complete($withdrawal)->assertUnprocessable()->assertJsonValidationErrors('status');

        $this->assertSame([], Storage::disk(config('filesystems.accounting_disk'))->allFiles());
    }

    public function test_completing_needs_a_step_up(): void
    {
        $admin = AdminUser::factory()->create(['role' => 'admin']);
        $admin->forceFill(['mfa_required' => true, 'mfa_enabled' => true])->save();
        $withdrawal = $this->approvedWithdrawal($admin);

        Sanctum::actingAs($admin);
        $this->complete($withdrawal)->assertStatus(403)->assertJsonPath('code', 'mfa_step_up_required');

        $this->assertSame(WithdrawalStatus::Approved, $withdrawal->fresh()->status);
    }

    public function test_the_proof_can_be_downloaded(): void
    {
        Storage::fake(config('filesystems.accounting_disk'));
        $admin = AdminUser::factory()->create(['role' => 'admin']);
        $withdrawal = $this->approvedWithdrawal($admin);
        $this->actingAsSteppedUp($admin);
        $this->complete($withdrawal)->assertOk();

        $this->get("/api/withdrawals/{$withdrawal->id}/proof")->assertOk()->assertDownload();
    }

    public function test_index_flags_an_affiliate_withdrawal_whose_bank_details_changed_since_last_approval(): void
    {
        $admin = AdminUser::factory()->superAdmin()->create();
        $affiliate = Affiliate::query()->create([
            'business_name' => 'Acme', 'markup_pct' => 10, 'max_markup_pct' => 30, 'status' => 'active',
        ]);

        $first = Withdrawal::query()->create([
            'owner_type' => 'affiliate', 'owner_id' => $affiliate->id, 'amount' => 10_000,
            'bank_name' => 'Maybank', 'bank_account_no' => '111', 'bank_account_holder' => 'Acme',
            'status' => WithdrawalStatus::Approved, 'approved_by' => $admin->id,
        ]);
        $second = Withdrawal::query()->create([
            'owner_type' => 'affiliate', 'owner_id' => $affiliate->id, 'amount' => 5_000,
            'bank_name' => 'CIMB', 'bank_account_no' => '999', 'bank_account_holder' => 'Someone Else',
            'status' => WithdrawalStatus::Pending,
        ]);

        $this->actingAsSteppedUp($admin);
        $response = $this->getJson('/api/withdrawals');

        $response->assertOk();
        $byId = collect($response->json('withdrawals'))->keyBy('id');
        $this->assertNull($byId[$first->id]['bank_details_changed_since_last_approval']);
        $this->assertTrue($byId[$second->id]['bank_details_changed_since_last_approval']);
    }

    public function test_index_does_not_flag_an_affiliate_withdrawal_with_unchanged_bank_details(): void
    {
        $admin = AdminUser::factory()->superAdmin()->create();
        $affiliate = Affiliate::query()->create([
            'business_name' => 'Acme', 'markup_pct' => 10, 'max_markup_pct' => 30, 'status' => 'active',
        ]);

        Withdrawal::query()->create([
            'owner_type' => 'affiliate', 'owner_id' => $affiliate->id, 'amount' => 10_000,
            'bank_name' => 'Maybank', 'bank_account_no' => '111', 'bank_account_holder' => 'Acme',
            'status' => WithdrawalStatus::Completed, 'approved_by' => $admin->id, 'processed_at' => now(),
        ]);
        $second = Withdrawal::query()->create([
            'owner_type' => 'affiliate', 'owner_id' => $affiliate->id, 'amount' => 5_000,
            'bank_name' => 'Maybank', 'bank_account_no' => '111', 'bank_account_holder' => 'Acme',
            'status' => WithdrawalStatus::Pending,
        ]);

        $this->actingAsSteppedUp($admin);
        $response = $this->getJson('/api/withdrawals');

        $response->assertOk();
        $byId = collect($response->json('withdrawals'))->keyBy('id');
        $this->assertFalse($byId[$second->id]['bank_details_changed_since_last_approval']);
    }

    public function test_index_never_flags_a_platform_withdrawal(): void
    {
        $admin = AdminUser::factory()->create(['role' => 'admin']);
        $this->actingAsSteppedUp($admin);
        Withdrawal::query()->create([
            'owner_type' => 'platform', 'amount' => 5_000, 'bank_name' => 'Maybank', 'bank_account_no' => '123',
            'bank_account_holder' => 'KRS', 'status' => WithdrawalStatus::Pending, 'requested_by' => $admin->id,
        ]);

        $response = $this->getJson('/api/withdrawals');

        $response->assertOk();
        $this->assertNull($response->json('withdrawals.0.bank_details_changed_since_last_approval'));
    }
}
