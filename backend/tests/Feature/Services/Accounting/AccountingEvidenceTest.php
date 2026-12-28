<?php

namespace Tests\Feature\Services\Accounting;

use App\Models\AccountingEvidence;
use App\Models\AccountingPeriodClose;
use App\Models\AdminUser;
use App\Models\BudgetEnvelope;
use App\Models\BudgetEnvelopePosting;
use App\Models\LedgerEntry;
use App\Models\Supplier;
use App\Models\SupplierTransfer;
use App\Models\Withdrawal;
use App\Services\Accounting\AccountingEvidenceService;
use App\Services\Accounting\BudgetEnvelopeService;
use App\Services\Accounting\EnvelopePostingType;
use App\Services\Accounting\EvidenceSubject;
use App\Services\Accounting\ExpenseCategory;
use App\Services\Accounting\FundType;
use App\Services\Accounting\MonthCloseService;
use App\Services\Accounting\PaidFrom;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Withdrawal\WithdrawalStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\ProvesBankStatements;
use Tests\TestCase;

/**
 * ADR-083 2026-11-25 addendum, decisions 5 and 6: a month can't close while
 * a record that moved real money has neither a proof file that exists nor a
 * written reason, and late proof goes into one append-only evidence store.
 */
class AccountingEvidenceTest extends TestCase
{
    use ProvesBankStatements;
    use RefreshDatabase;

    private AdminUser $admin;

    private BudgetEnvelope $operations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->proveBankStatements(2026, 9);
        $this->proveBankStatements(2026, 10);
        Storage::fake(config('filesystems.accounting_disk'));
        Storage::fake(config('filesystems.wallet_receipts_disk'));
        Carbon::setTestNow('2026-11-05 10:00:00');
        $this->admin = AdminUser::factory()->create();
        $this->operations = BudgetEnvelope::query()->firstOrCreate(['name' => 'Operations']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function evidence(): AccountingEvidenceService
    {
        return app(AccountingEvidenceService::class);
    }

    /** @return list<array{subject_type: string, subject_id: int, problem: string}> */
    private function gaps(int $year = 2026, int $month = 10): array
    {
        return array_map(fn (array $g) => ['subject_type' => $g['subject_type'], 'subject_id' => $g['subject_id'], 'problem' => $g['problem']], $this->evidence()->gapsFor($year, $month));
    }

    private function expense(string $date = '2026-10-10', ?UploadedFile $receipt = null): BudgetEnvelopePosting
    {
        return (new BudgetEnvelopeService)->post(EnvelopePostingType::Expense, [['budget_envelope_id' => $this->operations->id, 'amount_sen' => -500]], $date, 'hosting', $this->admin->id, expenseCategory: ExpenseCategory::Software, receipt: $receipt);
    }

    private function receipt(): UploadedFile
    {
        return UploadedFile::fake()->create('receipt.pdf', 10, 'application/pdf');
    }

    public function test_an_expense_without_a_receipt_blocks_the_close_and_is_listed(): void
    {
        $posting = $this->expense();

        $this->assertSame([['subject_type' => 'envelope_posting', 'subject_id' => $posting->id, 'problem' => 'no_proof']], $this->gaps());

        AccountingPeriodClose::query()->create([
            'period_month' => '2026-09-01', 'operating_profit_sen' => 0, 'prior_adjustment_sen' => 0, 'allocated_sen' => 0,
            'profit_lines' => [], 'cash_balances' => [], 'equation' => [], 'gap_sen' => 0, 'closed_by' => $this->admin->id,
        ]);
        $preview = app(MonthCloseService::class)->preview(2026, 10);
        $this->assertStringContainsString('1 money record', $preview['blocked_reason']);
        $this->assertCount(1, $preview['proof_gaps']);
        $this->assertSame(500, $preview['proof_gaps'][0]['amount_sen']);
        $this->assertSame('2026-10-10', $preview['proof_gaps'][0]['date']);
    }

    public function test_every_real_money_posting_type_needs_proof_and_the_internal_ones_do_not(): void
    {
        $envelopes = new BudgetEnvelopeService;
        $line = fn (int $sen) => [['budget_envelope_id' => $this->operations->id, 'amount_sen' => $sen]];
        $other = BudgetEnvelope::query()->firstOrCreate(['name' => 'Savings']);

        $funding = $envelopes->post(EnvelopePostingType::Funding, $line(10000), '2026-10-01', 'loan', $this->admin->id, counterparty: PaidFrom::Lokman, fundType: FundType::Loan);
        $paidOnBehalf = $envelopes->post(EnvelopePostingType::DirectorPaidExpense, [['budget_envelope_id' => $this->operations->id, 'amount_sen' => 300], ['budget_envelope_id' => $this->operations->id, 'amount_sen' => -300]], '2026-10-02', 'domain', $this->admin->id, counterparty: PaidFrom::Farres, expenseCategory: ExpenseCategory::Software);
        $repayment = $envelopes->post(EnvelopePostingType::Repayment, $line(-1000), '2026-10-03', 'repay', $this->admin->id, counterparty: PaidFrom::Lokman);
        $envelopes->post(EnvelopePostingType::Transfer, [['budget_envelope_id' => $this->operations->id, 'amount_sen' => -200], ['budget_envelope_id' => $other->id, 'amount_sen' => 200]], '2026-10-04', 'move', $this->admin->id);

        $this->assertEqualsCanonicalizing(
            [$funding->id, $paidOnBehalf->id, $repayment->id],
            array_column($this->gaps(), 'subject_id'),
        );
    }

    public function test_a_voided_expense_and_its_reversal_need_no_proof(): void
    {
        $posting = $this->expense();
        (new BudgetEnvelopeService)->void($posting, 'typo', $this->admin->id);

        $this->assertSame([], $this->gaps());
    }

    /**
     * ADR-083 2026-11-25 (Monthly Summary speed) addendum, decision 1: a file
     * found once is remembered (stored files are never replaced or deleted
     * by the app), so the page doesn't ask R2 again. Close and the pack
     * always ask; a file they don't find is forgotten and shows as a gap.
     */
    public function test_a_file_found_once_is_remembered_until_a_fresh_check_misses_it(): void
    {
        $posting = $this->expense(receipt: $this->receipt());
        $this->assertSame([], $this->gaps());

        Storage::disk(config('filesystems.accounting_disk'))->delete($posting->receipt_path);
        $this->assertSame([], $this->gaps(), 'the page trusts a file it already found');

        $gap = [['subject_type' => 'envelope_posting', 'subject_id' => $posting->id, 'problem' => 'file_missing']];
        $fresh = array_map(fn (array $g) => ['subject_type' => $g['subject_type'], 'subject_id' => $g['subject_id'], 'problem' => $g['problem']], $this->evidence()->gapsFor(2026, 10, fresh: true));
        $this->assertSame($gap, $fresh);
        $this->assertSame($gap, $this->gaps(), 'a fresh miss is forgotten, so the page shows it');
    }

    public function test_a_missing_file_is_asked_for_again_on_every_read(): void
    {
        $posting = $this->expense(receipt: $this->receipt());
        $disk = Storage::disk(config('filesystems.accounting_disk'));
        $bytes = $disk->get($posting->receipt_path);
        $disk->delete($posting->receipt_path);

        $this->assertSame([['subject_type' => 'envelope_posting', 'subject_id' => $posting->id, 'problem' => 'file_missing']], $this->gaps());

        $disk->put($posting->receipt_path, $bytes);
        $this->assertSame([], $this->gaps());
    }

    public function test_close_refuses_naming_each_record_whose_file_it_cannot_find(): void
    {
        AccountingPeriodClose::query()->create([
            'period_month' => '2026-09-01', 'operating_profit_sen' => 0, 'prior_adjustment_sen' => 0, 'allocated_sen' => 0,
            'profit_lines' => [], 'cash_balances' => [], 'equation' => [], 'gap_sen' => 0, 'closed_by' => $this->admin->id,
        ]);
        $posting = $this->expense(receipt: $this->receipt());
        $this->assertSame([], $this->gaps());
        Storage::disk(config('filesystems.accounting_disk'))->delete($posting->receipt_path);

        try {
            app(MonthCloseService::class)->close(2026, 10, [], [], null, $this->admin->id);
            $this->fail('the close should refuse');
        } catch (ValidationException $e) {
            $this->assertStringContainsString("#{$posting->id} (file missing)", $e->getMessage());
        }
    }

    public function test_a_written_reason_or_a_late_file_clears_the_gap(): void
    {
        $first = $this->expense();
        $second = $this->expense('2026-10-11');

        $this->evidence()->add(EvidenceSubject::EnvelopePosting, $first->id, null, 'Vendor never issued a receipt; paid by card, see bank statement 10 Oct.', $this->admin->id);
        $late = $this->evidence()->add(EvidenceSubject::EnvelopePosting, $second->id, $this->receipt(), null, $this->admin->id);

        $this->assertSame([], $this->gaps());
        $this->assertStringStartsWith('accounting/evidence/2026/10/', $late->path);
        Storage::disk(config('filesystems.accounting_disk'))->assertExists($late->path);
    }

    public function test_evidence_needs_a_file_or_a_real_reason(): void
    {
        $posting = $this->expense();

        $this->expectException(ValidationException::class);
        $this->evidence()->add(EvidenceSubject::EnvelopePosting, $posting->id, null, 'n/a', $this->admin->id);
    }

    public function test_evidence_is_refused_for_a_record_that_needs_none(): void
    {
        $other = BudgetEnvelope::query()->firstOrCreate(['name' => 'Savings']);
        $transfer = (new BudgetEnvelopeService)->post(EnvelopePostingType::Transfer, [['budget_envelope_id' => $this->operations->id, 'amount_sen' => -200], ['budget_envelope_id' => $other->id, 'amount_sen' => 200]], '2026-10-04', 'move', $this->admin->id);

        $this->expectException(ValidationException::class);
        $this->evidence()->add(EvidenceSubject::EnvelopePosting, $transfer->id, $this->receipt(), null, $this->admin->id);
    }

    /** Decision 6: proof never moves money, so it is allowed on a closed month. */
    public function test_late_proof_is_accepted_on_a_closed_month_and_evidence_is_append_only(): void
    {
        $posting = $this->expense();
        AccountingPeriodClose::query()->create([
            'period_month' => '2026-10-01', 'operating_profit_sen' => 0, 'prior_adjustment_sen' => 0, 'allocated_sen' => 0,
            'profit_lines' => [], 'cash_balances' => [], 'equation' => [], 'gap_sen' => 0, 'closed_by' => $this->admin->id,
        ]);

        $evidence = $this->evidence()->add(EvidenceSubject::EnvelopePosting, $posting->id, $this->receipt(), null, $this->admin->id);
        $this->assertSame([], $this->gaps());

        $this->expectException(\LogicException::class);
        $evidence->update(['note' => 'changed']);
    }

    public function test_supplier_transfers_need_proof_unless_voided(): void
    {
        $supplier = Supplier::query()->create(['name' => 'Digiflazz', 'slug' => 'digiflazz', 'api_config' => [], 'currency' => 'IDR']);
        $make = fn (array $a = []) => SupplierTransfer::query()->create([
            'transferred_on' => '2026-10-16', 'supplier_id' => $supplier->id, 'source_channel' => 'wise',
            'amount_myr_sent' => 50000, 'fee_myr' => 0, 'currency' => 'IDR', 'amount_foreign_received' => '50000.0000', ...$a,
        ]);
        $open = $make();
        $make(['voided_at' => '2026-10-17 00:00:00', 'void_reason' => 'duplicate']);

        $this->assertSame([['subject_type' => 'supplier_transfer', 'subject_id' => $open->id, 'problem' => 'no_proof']], $this->gaps());
    }

    public function test_wallet_manual_credits_and_closure_refunds_need_proof_but_chip_top_ups_do_not(): void
    {
        $entry = fn (string $type, ?string $refType, string $at) => LedgerEntry::query()->forceCreate([
            'owner_type' => LedgerOwnerType::ResellerWallet->value, 'owner_id' => 1, 'type' => $type, 'amount' => $type === 'wallet_topup' ? 5000 : -5000,
            'reference_type' => $refType, 'reference_id' => $refType === null ? null : 1, 'created_at' => $at,
        ]);
        $manual = $entry('wallet_topup', null, '2026-10-05 02:00:00');
        $entry('wallet_topup', 'wallet_topup_attempt', '2026-10-05 03:00:00');
        $closure = $entry('wallet_closure_refund', null, '2026-10-06 02:00:00');

        $this->assertEqualsCanonicalizing([
            ['subject_type' => 'wallet_manual_credit', 'subject_id' => $manual->id, 'problem' => 'no_proof'],
            ['subject_type' => 'wallet_closure_refund', 'subject_id' => $closure->id, 'problem' => 'no_proof'],
        ], $this->gaps());
    }

    public function test_a_completed_payout_whose_proof_file_is_gone_is_a_gap(): void
    {
        $withdrawal = Withdrawal::query()->create([
            'owner_type' => 'affiliate', 'owner_id' => 1, 'amount' => 5000, 'bank_name' => 'Maybank', 'bank_account_no' => '1',
            'bank_account_holder' => 'A', 'status' => WithdrawalStatus::Completed, 'processed_at' => '2026-10-07 02:00:00',
            'transferred_on' => '2026-10-07', 'bank_reference' => 'REF', 'proof_path' => 'accounting/withdrawal-payouts/2026/10/gone.pdf',
        ]);

        $this->assertSame([['subject_type' => 'withdrawal', 'subject_id' => $withdrawal->id, 'problem' => 'file_missing']], $this->gaps());
    }

    public function test_only_the_months_own_records_are_listed(): void
    {
        $this->expense('2026-09-30');
        $this->assertSame([], $this->gaps(2026, 10));
        $this->assertCount(1, $this->gaps(2026, 9));
    }

    public function test_the_admin_adds_a_reason_through_the_api_and_downloads_a_file(): void
    {
        $posting = $this->expense();
        $super = AdminUser::factory()->superAdmin()->create();
        $this->actingAsSteppedUp($super);

        $this->postJson('/api/accounting/evidence', ['subject_type' => 'envelope_posting', 'subject_id' => $posting->id, 'note' => 'short'])
            ->assertUnprocessable()->assertJsonValidationErrors('note');

        $this->post('/api/accounting/evidence', ['subject_type' => 'envelope_posting', 'subject_id' => $posting->id, 'file' => $this->receipt()], ['Accept' => 'application/json'])
            ->assertCreated();

        $evidence = AccountingEvidence::query()->where('subject_type', EvidenceSubject::EnvelopePosting)->sole();
        $this->assertSame($super->id, $evidence->created_by);
        $this->get("/api/accounting/evidence/{$evidence->id}/file")->assertOk()->assertDownload();
        $this->assertSame([], $this->gaps());
    }
}
