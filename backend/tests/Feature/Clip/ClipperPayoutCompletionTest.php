<?php

namespace Tests\Feature\Clip;

use App\Jobs\SendClipperEmailJob;
use App\Models\AdminUser;
use App\Models\BudgetEnvelope;
use App\Models\BudgetEnvelopePosting;
use App\Models\Clip;
use App\Models\LedgerEntry;
use App\Models\PlatformSettings;
use App\Models\Withdrawal;
use App\Models\WithdrawalChange;
use App\Services\Accounting\BudgetEnvelopeService;
use App\Services\Accounting\ExpenseCategory;
use App\Services\Clip\ClipCreditService;
use App\Services\Clipper\ClipperPayoutService;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Services\Withdrawal\WithdrawalPayoutService;
use App\Services\Withdrawal\WithdrawalStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Lottery;
use Illuminate\Validation\ValidationException;
use Tests\Support\ClipPayoutFixtures;
use Tests\TestCase;

/**
 * ADR-148 PR 6: a clipper ticket from approve to paid (S14–S16, S19, W6–W8). The ticket opens
 * on 1 Dec for X + Y = 12,000 sen; it is approved and completed in December.
 */
class ClipperPayoutCompletionTest extends TestCase
{
    use ClipPayoutFixtures;
    use RefreshDatabase;

    private BudgetEnvelope $envelope;

    private AdminUser $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpClipPayouts();
        Storage::fake(config('filesystems.accounting_disk'));
        $this->envelope = BudgetEnvelope::query()->firstOrCreate(['name' => 'Marketing Budget']);
        PlatformSettings::current()->update(['clip_payout_envelope_id' => $this->envelope->id]);
        $this->admin = AdminUser::factory()->superAdmin()->create();
    }

    protected function tearDown(): void
    {
        Lottery::determineResultNormally();
        parent::tearDown();
    }

    private function payouts(): WithdrawalPayoutService
    {
        return app(WithdrawalPayoutService::class);
    }

    /** @return array{0: Withdrawal, 1: Clip, 2: Clip} */
    private function ticket(): array
    {
        $x = $this->earningClip(6_000);
        $y = $this->earningClip(6_000);
        $this->at('2026-11-30 16:10:00');
        $ticket = app(ClipperPayoutService::class)->openMonthly($this->clipper->refresh());
        $this->assertSame(12_000, $ticket->amount);

        return [$ticket, $x, $y];
    }

    private function complete(Withdrawal $ticket, ?int $fee = null): Withdrawal
    {
        return $this->payouts()->recordPayout($ticket, $this->admin, '2026-12-03', 'TT-778812', UploadedFile::fake()->image('transfer.png'), $fee);
    }

    private function balance(): int
    {
        return app(LedgerService::class)->balance(LedgerOwnerType::Clipper, $this->clipper->id);
    }

    public function test_approve_debits_the_ticket_and_completion_posts_its_gross_as_an_advertising_expense(): void
    {
        [$ticket] = $this->ticket();
        $this->at('2026-12-03 02:00:00');

        $this->payouts()->approve($ticket, $this->admin);
        $this->assertSame(0, $this->balance());

        $paid = $this->complete($ticket->refresh());

        $this->assertSame(WithdrawalStatus::Completed, $paid->status);
        $posting = BudgetEnvelopePosting::query()->sole();
        $this->assertSame([$paid->id, 12_000, ExpenseCategory::Advertising, null, "withdrawal:{$paid->id}", '2026-12-03'], [
            $posting->withdrawal_id, $posting->amount_sen, $posting->expense_category, $posting->campaign_id, $posting->reference_no, $posting->transaction_date->format('Y-m-d'),
        ]);
        $this->assertSame(-12_000, (int) $posting->lines()->sum('amount_sen'));
        Bus::assertDispatched(SendClipperEmailJob::class, fn ($job) => str_contains($job->copy['body'], 'RM120.00') && $job->copy['subject'] === 'Your PekanClip payout was sent');

        // S19: the payout's cash record cannot be voided.
        $this->expectException(ValidationException::class);
        app(BudgetEnvelopeService::class)->void($posting, 'oops', $this->admin->id);
    }

    public function test_a_reversal_after_the_ticket_opened_shrinks_it_at_approval_with_an_audit(): void
    {
        [$ticket, , $y] = $this->ticket();
        $this->at('2026-12-02 01:00:00');
        $this->reject($y); // 6,000 reversed after the ticket opened

        $approved = $this->payouts()->approve($ticket, $this->admin);

        $this->assertSame([WithdrawalStatus::Approved, 6_000], [$approved->status, $approved->amount]);
        $this->assertSame([12_000, 6_000], [WithdrawalChange::query()->sole()->old_value, WithdrawalChange::query()->sole()->new_value]);
        $this->assertSame(0, $this->balance());
    }

    public function test_below_the_minimum_at_approval_the_ticket_is_rejected_and_nothing_is_debited(): void
    {
        [$ticket, $x, $y] = $this->ticket();
        $this->at('2026-12-02 01:00:00');
        $this->reject($y);
        app(ClipCreditService::class)->sendToReview($x->id); // X's 6,000 now waits for review

        $result = $this->payouts()->approve($ticket, $this->admin);

        $this->assertSame(WithdrawalStatus::Rejected, $result->status);
        $this->assertStringContainsString('below the RM50.00 minimum', $result->refresh()->admin_note);
        $this->assertSame(0, LedgerEntry::query()->where('type', 'withdrawal')->count());
        $this->assertSame(6_000, $this->balance());
    }

    public function test_a_foreign_payout_records_the_fee_the_bank_charged_and_posts_the_gross(): void
    {
        $this->bank($this->clipper, 'ID');
        [$ticket] = $this->ticket();
        $this->assertSame(1_468, $ticket->transfer_fee_sen);
        $this->at('2026-12-03 02:00:00');

        $this->payouts()->updateTransferFee($ticket, 1_500, $this->admin);
        $this->payouts()->approve($ticket, $this->admin);
        $paid = $this->complete($ticket->refresh(), fee: 1_600);

        $this->assertSame([12_000, 1_600], [$paid->amount, $paid->transfer_fee_sen]);
        $this->assertSame([[1_468, 1_500], [1_500, 1_600]], WithdrawalChange::query()->orderBy('id')->get()->map(fn ($c) => [$c->old_value, $c->new_value])->all());
        $posting = BudgetEnvelopePosting::query()->sole();
        $this->assertSame(12_000, $posting->amount_sen, 'bank out = gross: RM104.00 sent + RM16.00 fee');
        $this->assertStringContainsString('RM104.00 sent + RM16.00 TT fee', $posting->description);
    }

    /**
     * Security review 2026-12-06: the fee was checked against the payout only when edited, so a
     * ticket shrunk at approval could go out as "RM-10 sent + RM70 fee". Approval now refuses
     * until the fee is corrected, and changes nothing.
     */
    public function test_approval_that_would_shrink_a_ticket_below_its_fee_is_refused(): void
    {
        PlatformSettings::current()->update(['clip_payout_min_foreign_sen' => 5_000]);
        $this->bank($this->clipper, 'ID');
        [$ticket, , $y] = $this->ticket();
        $this->payouts()->updateTransferFee($ticket, 7_000, $this->admin); // below 12,000 when set
        $this->at('2026-12-02 01:00:00');
        $this->reject($y); // the ticket can now pay only 6,000

        try {
            $this->payouts()->approve($ticket, $this->admin);
            $this->fail('expected the fee to be refused');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('transfer_fee_sen', $e->errors());
        }

        $ticket->refresh();
        $this->assertSame([WithdrawalStatus::Pending, 12_000, 7_000], [$ticket->status, $ticket->amount, $ticket->transfer_fee_sen]);
        $this->assertSame(1, WithdrawalChange::query()->count()); // only the fee edit
    }

    public function test_a_malaysian_payout_has_no_transfer_fee(): void
    {
        [$ticket] = $this->ticket();

        $this->expectException(ValidationException::class);
        $this->payouts()->updateTransferFee($ticket, 100, $this->admin);
    }

    public function test_completion_is_refused_until_the_payout_envelope_is_set(): void
    {
        [$ticket] = $this->ticket();
        $this->at('2026-12-03 02:00:00');
        $this->payouts()->approve($ticket, $this->admin);
        PlatformSettings::current()->update(['clip_payout_envelope_id' => null]);

        try {
            $this->complete($ticket->refresh());
            $this->fail('expected a refusal');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('envelope', $e->errors());
        }
        $this->assertSame(WithdrawalStatus::Approved, $ticket->refresh()->status);
        $this->assertSame(0, BudgetEnvelopePosting::query()->count());
    }
}
