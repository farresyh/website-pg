<?php

namespace Tests\Feature\Services\Accounting;

use App\Models\AdminUser;
use App\Models\BudgetEnvelope;
use App\Models\BudgetEnvelopePosting;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Models\SupplierTransfer;
use App\Services\Accounting\BudgetEnvelopeService;
use App\Services\Accounting\EnvelopePostingType;
use App\Services\Accounting\FundType;
use App\Services\Accounting\PaidFrom;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * ADR-083 2026-12-29 addendum, decisions 5 to 7: one real payment is one
 * record. The same form sent twice records once, a second record that looks
 * like the first needs a written reason, and one bank debit that repays a
 * director from several envelopes is one posting.
 */
class PaymentRecordGuardsTest extends TestCase
{
    use RefreshDatabase;

    private AdminUser $admin;

    private BudgetEnvelope $rolling;

    private BudgetEnvelope $ops;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.accounting_disk'));
        $this->admin = AdminUser::factory()->superAdmin()->create();
        Sanctum::actingAs($this->admin);
        $this->rolling = BudgetEnvelope::query()->where('name', 'Capital Rolling')->firstOrFail();
        $this->ops = BudgetEnvelope::query()->where('name', 'Maintenance / Operations')->firstOrFail();
        $this->supplier = Supplier::query()->create(['name' => 'Digiflazz', 'slug' => 'digiflazz', 'api_config' => [], 'currency' => 'IDR']);
        // No market rate is stored, so TransferSpread flags nothing here.
    }

    private function expense(array $over = [])
    {
        return $this->postJson('/api/accounting/envelope-postings', [
            'type' => 'expense', 'transaction_date' => '2026-10-10', 'description' => 'Hosting', 'expense_category' => 'software',
            'lines' => [['budget_envelope_id' => $this->ops->id, 'amount_sen' => -5000]],
            ...$over,
        ]);
    }

    private function transfer(array $over = [])
    {
        return $this->postJson("/api/accounting/suppliers/{$this->supplier->id}/transfers", [
            'transferred_on' => '2026-10-10', 'source_channel' => 'wise', 'amount_myr_sent' => 100_000, 'fee_myr' => 250,
            'currency' => 'IDR', 'amount_foreign_received' => 3_700_000,
            ...$over,
        ]);
    }

    private function files(): int
    {
        return count(Storage::disk(config('filesystems.accounting_disk'))->allFiles());
    }

    public function test_the_same_posting_form_sent_twice_records_once_and_keeps_one_file(): void
    {
        $key = (string) Str::uuid();
        $first = $this->expense(['idempotency_key' => $key, 'receipt' => UploadedFile::fake()->create('r.pdf', 5, 'application/pdf')])->assertCreated();
        $second = $this->expense(['idempotency_key' => $key, 'receipt' => UploadedFile::fake()->create('r.pdf', 5, 'application/pdf')])->assertCreated();

        $this->assertSame($first->json('posting.id'), $second->json('posting.id'));
        $this->assertSame(1, BudgetEnvelopePosting::query()->count());
        $this->assertSame(-5000, $this->ops->balanceSen());
        $this->assertSame(1, $this->files());
    }

    public function test_a_used_form_key_with_other_details_is_refused_and_names_the_record(): void
    {
        $key = (string) Str::uuid();
        $id = $this->expense(['idempotency_key' => $key])->json('posting.id');

        $this->expense(['idempotency_key' => $key, 'lines' => [['budget_envelope_id' => $this->ops->id, 'amount_sen' => -9000]]])
            ->assertUnprocessable()->assertJsonValidationErrors('idempotency_key')->assertSee("#{$id}");
        $this->assertSame(1, BudgetEnvelopePosting::query()->count());
    }

    /** The marketing voucher writes its own keys in the same column; a form can never take one. */
    public function test_a_form_key_must_be_a_uuid_and_cannot_meet_a_voucher_key(): void
    {
        $this->expense(['idempotency_key' => 'voucher:1:issue'])->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
        $key = (string) Str::uuid();
        $this->expense(['idempotency_key' => $key])->assertCreated();
        $this->assertSame("form:{$key}", BudgetEnvelopePosting::query()->value('idempotency_key'));
    }

    public function test_a_posting_that_looks_like_an_earlier_one_needs_a_reason(): void
    {
        $id = $this->expense()->json('posting.id');

        $this->expense(['description' => 'Hosting again', 'receipt' => UploadedFile::fake()->create('r.pdf', 5, 'application/pdf')])
            ->assertUnprocessable()->assertJsonValidationErrors('duplicate_reason')->assertSee("#{$id}");
        $this->assertSame(0, $this->files());
        $this->expense(['duplicate_reason' => 'short'])->assertUnprocessable();

        $this->expense(['duplicate_reason' => 'Two servers were billed on the same day.'])->assertCreated();
        $this->assertSame([null, 'Two servers were billed on the same day.'], BudgetEnvelopePosting::query()->orderBy('id')->pluck('duplicate_reason')->all());
    }

    public function test_the_same_reference_is_a_candidate_even_with_another_amount_and_date(): void
    {
        $this->expense(['reference_no' => 'MBB-778'])->assertCreated();
        $this->expense(['reference_no' => ' mbb-778 ', 'transaction_date' => '2026-10-12', 'lines' => [['budget_envelope_id' => $this->ops->id, 'amount_sen' => -7000]]])
            ->assertUnprocessable()->assertJsonValidationErrors('duplicate_reason');
    }

    /** Production's own case: three KOL fees of RM100 on one day, each with its own bank reference. */
    public function test_the_same_amount_on_the_same_day_with_another_reference_is_another_payment(): void
    {
        $this->expense(['reference_no' => 'MBB-1'])->assertCreated();
        $this->expense(['reference_no' => 'MBB-2'])->assertCreated();
        $this->expense()->assertUnprocessable()->assertJsonValidationErrors('duplicate_reason');

        $this->transfer(['reference_no' => 'WISE-1'])->assertCreated();
        $this->transfer(['reference_no' => 'WISE-2'])->assertCreated();
        $this->transfer()->assertUnprocessable();
    }

    public function test_a_voided_posting_another_day_another_amount_and_another_director_are_not_candidates(): void
    {
        $id = $this->expense()->json('posting.id');
        $this->expense(['transaction_date' => '2026-10-11'])->assertCreated();
        $this->expense(['lines' => [['budget_envelope_id' => $this->ops->id, 'amount_sen' => -5001]]])->assertCreated();
        $this->postJson("/api/accounting/envelope-postings/{$id}/void", ['reason' => 'typed twice'])->assertCreated();
        $this->expense()->assertCreated();

        $loan = fn (string $director) => $this->postJson('/api/accounting/envelope-postings', [
            'type' => 'funding', 'transaction_date' => '2026-10-10', 'description' => 'Loan', 'counterparty' => $director, 'fund_type' => 'loan',
            'lines' => [['budget_envelope_id' => $this->rolling->id, 'amount_sen' => 5000]],
        ]);
        $loan(PaidFrom::directors()[0]->value)->assertCreated();
        $loan(PaidFrom::directors()[1]->value)->assertCreated();
        $loan(PaidFrom::directors()[1]->value)->assertUnprocessable();
    }

    /** Moving money between envelopes is no payment, so the same move twice is not a double payment. */
    public function test_an_envelope_transfer_is_never_a_candidate(): void
    {
        $move = ['type' => 'transfer', 'expense_category' => null, 'lines' => [['budget_envelope_id' => $this->rolling->id, 'amount_sen' => -100], ['budget_envelope_id' => $this->ops->id, 'amount_sen' => 100]]];
        $this->expense($move)->assertCreated();
        $this->expense($move)->assertCreated();
    }

    public function test_the_same_transfer_form_sent_twice_records_once(): void
    {
        $key = (string) Str::uuid();
        $form = fn () => $this->transfer(['idempotency_key' => $key, 'receipt' => UploadedFile::fake()->create('w.pdf', 5, 'application/pdf')])->assertCreated();
        $this->assertSame($form()->json('transfer.id'), $form()->json('transfer.id'));

        $this->assertSame(1, SupplierTransfer::query()->count());
        $this->assertSame(1, SupplierLedgerEntry::query()->count());
        $this->assertSame('3700000.0000', $this->supplier->supplierLedgerBalance());
        $this->assertSame(1, $this->files());

        $this->transfer(['idempotency_key' => $key, 'amount_myr_sent' => 100_001])->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
        $this->transfer(['idempotency_key' => $key, 'fee_myr' => 251])->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
    }

    public function test_a_transfer_that_looks_like_an_earlier_one_needs_a_reason(): void
    {
        $id = $this->transfer(['reference_no' => 'WISE-1'])->json('transfer.id');
        $this->transfer()->assertUnprocessable()->assertJsonValidationErrors('duplicate_reason')->assertSee("#{$id}");
        $this->transfer(['reference_no' => 'wise-1', 'amount_myr_sent' => 90_000, 'transferred_on' => '2026-10-12'])->assertUnprocessable();
        $this->assertSame(1, SupplierLedgerEntry::query()->count());

        $this->transfer(['duplicate_reason' => 'Two top-ups were sent that afternoon.'])->assertCreated();
        $this->assertSame('Two top-ups were sent that afternoon.', SupplierTransfer::query()->orderByDesc('id')->value('duplicate_reason'));

        // A voided transfer is no candidate.
        $this->postJson("/api/accounting/supplier-transfers/{$id}/void", ['reason' => 'never arrived'])->assertSuccessful();
        $this->transfer(['reference_no' => 'WISE-1', 'amount_myr_sent' => 80_000])->assertCreated();
    }

    /** The planned RM605.34 + RM33.00 repayment: one bank debit of RM638.34, one record, one proof. */
    public function test_one_repayment_takes_the_exact_total_from_several_envelopes(): void
    {
        $service = app(BudgetEnvelopeService::class);
        $director = PaidFrom::Lokman;
        $service->post(EnvelopePostingType::Funding, [['budget_envelope_id' => $this->rolling->id, 'amount_sen' => 60_534], ['budget_envelope_id' => $this->ops->id, 'amount_sen' => 3_400]], '2026-10-01', 'loan', $this->admin->id, $director, FundType::Loan);
        $repay = fn (int $ops) => $this->postJson('/api/accounting/envelope-postings', [
            'type' => 'repayment', 'transaction_date' => '2026-10-20', 'description' => 'Repay', 'counterparty' => $director->value,
            'lines' => [['budget_envelope_id' => $this->rolling->id, 'amount_sen' => -60_534], ['budget_envelope_id' => $this->ops->id, 'amount_sen' => $ops]],
        ]);

        // The loan cap is checked on the total, not line by line, and a line can't put money back.
        $repay(-3_401)->assertUnprocessable()->assertJsonValidationErrors('lines');
        $repay(3_300)->assertUnprocessable()->assertJsonValidationErrors('lines');
        $id = $repay(-3_300)->assertCreated()->assertJsonPath('posting.amount_sen', 63_834)->json('posting.id');

        $this->assertSame([0, 100, 100], [$this->rolling->balanceSen(), $this->ops->balanceSen(), $service->loanBalanceSen($director)]);
        $account = collect($service->directorAccounts(2026, 10))->firstWhere('director', $director->label());
        $this->assertSame([63_834, 100], [$account['repaid_sen'], $account['closing_sen']]);

        $this->postJson("/api/accounting/envelope-postings/{$id}/void", ['reason' => 'bank bounced it'])->assertCreated();
        $this->assertSame([60_534, 3_400, 63_934], [$this->rolling->balanceSen(), $this->ops->balanceSen(), $service->loanBalanceSen($director)]);
    }
}
