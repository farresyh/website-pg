<?php

namespace App\Services\Withdrawal;

use App\Jobs\SendClipperEmailJob;
use App\Models\AdminUser;
use App\Models\Clipper;
use App\Models\LedgerAccount;
use App\Models\PlatformSettings;
use App\Models\Withdrawal;
use App\Models\WithdrawalChange;
use App\Services\Accounting\AccountingFileStore;
use App\Services\Accounting\AccountingPeriod;
use App\Services\Accounting\BudgetEnvelopeService;
use App\Services\Accounting\EnvelopePostingType;
use App\Services\Accounting\ExpenseCategory;
use App\Services\Clipper\ClipperMailCopy;
use App\Services\Clipper\ClipperPayoutService;
use App\Services\Ledger\InsufficientBalanceException;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * The one writer of a withdrawal's review and payout, whoever is paid (ADR-148 S15, W7, W8;
 * moved from Admin\WithdrawalController and AffiliateWithdrawalService). Approve debits the
 * owner's ledger; completion records the transfer with its proof (ADR-083 2026-11-25 addendum,
 * decision 7).
 *
 * A clipper ticket adds three things:
 * - approve re-plans it first (S14): reversals or reviews after the ticket opened shrink it,
 *   audited, or reject it below the minimum;
 * - completion records the TT fee actually charged (S16, audited) and writes the payout's
 *   Envelope expense, the gross, in the same transaction (T7, decision 41), so the ledger debit,
 *   the clip "paid" line and the cash record always agree;
 * - the clipper is emailed after the commit (decision 42).
 *
 * Lock order: withdrawal, then the owner's ledger account (approve) or the envelopes (completion).
 * Nothing locks those and then a withdrawal, so there is no cycle.
 */
final class WithdrawalPayoutService
{
    public function __construct(
        private readonly LedgerService $ledger,
        private readonly ClipperPayoutService $clipperPayouts,
        private readonly BudgetEnvelopeService $envelopes,
    ) {}

    /**
     * WTH-5: at or above the threshold, a Super Admin who did not request it. The row lock
     * serialises two admins approving (or approve racing reject) the same ticket.
     */
    public function approve(Withdrawal $withdrawal, AdminUser $admin): Withdrawal
    {
        return DB::transaction(function () use ($withdrawal, $admin) {
            $locked = Withdrawal::query()->lockForUpdate()->findOrFail($withdrawal->id);
            if ($locked->status !== WithdrawalStatus::Pending) {
                throw ValidationException::withMessages(['status' => ['Only a pending withdrawal can be approved.']]);
            }

            if ($locked->amount >= config('withdrawals.maker_checker_threshold_sen')) {
                if ($admin->role !== 'super_admin') {
                    throw ValidationException::withMessages(['amount' => ['Withdrawals at or above the maker-checker threshold require Super Admin approval.']]);
                }
                if ($admin->id === $locked->requested_by) {
                    throw ValidationException::withMessages(['approved_by' => ['A different Super Admin must approve this withdrawal.']]);
                }
            }

            if ($locked->owner_type === LedgerOwnerType::Clipper->value && ! $this->replanClipperTicket($locked, $admin)) {
                return $locked;
            }

            try {
                $this->ledger->withdraw($locked->owner_type, $locked->owner_id, $locked->amount, referenceType: 'withdrawal', referenceId: $locked->id, createdBy: $admin->id);
            } catch (InsufficientBalanceException $e) {
                throw ValidationException::withMessages(['amount' => [$e->getMessage()]]);
            }

            $locked->update(['status' => WithdrawalStatus::Approved, 'approved_by' => $admin->id]);

            return $locked;
        });
    }

    /** Only from Pending: an Approved ticket's ledger debit is already written. */
    public function reject(Withdrawal $withdrawal, AdminUser $admin, ?string $note): Withdrawal
    {
        return DB::transaction(function () use ($withdrawal, $admin, $note) {
            $locked = Withdrawal::query()->lockForUpdate()->findOrFail($withdrawal->id);
            if ($locked->status !== WithdrawalStatus::Pending) {
                throw ValidationException::withMessages(['status' => ['Only a pending withdrawal can be rejected.']]);
            }

            $locked->update(['status' => WithdrawalStatus::Rejected, 'approved_by' => $admin->id, 'admin_note' => $note]);

            return $locked;
        });
    }

    /**
     * The transfer goes out first; this records it with its proof, the day it was sent (in this
     * open month, so `processed_at` and the Envelope posting fall in the same month) and the
     * bank's reference. `$transferFeeSen` is the TT fee the bank actually charged on a clipper's
     * foreign payout (S16); null keeps the ticket's.
     */
    public function recordPayout(Withdrawal $withdrawal, AdminUser $by, string $transferredOn, string $bankReference, UploadedFile $proof, ?int $transferFeeSen = null): Withdrawal
    {
        $isClipper = $withdrawal->owner_type === LedgerOwnerType::Clipper->value;
        $envelopeId = $isClipper ? $this->clipperPayoutEnvelopeId() : null;

        $paid = AccountingFileStore::storeThen($proof, config('filesystems.accounting_disk'), 'accounting/withdrawal-payouts', $transferredOn, fn (?string $path) => DB::transaction(function () use ($withdrawal, $by, $transferredOn, $bankReference, $path, $transferFeeSen, $isClipper, $envelopeId) {
            AccountingPeriod::assertTransferDate($transferredOn, 'transferred_on', 'The transfer date must be a day this month, not in the future. Record the payout on the day you send it.');
            $locked = Withdrawal::query()->lockForUpdate()->findOrFail($withdrawal->id);
            if ($locked->status !== WithdrawalStatus::Approved) {
                throw ValidationException::withMessages(['status' => ['Only an approved withdrawal can be marked completed.']]);
            }

            if ($isClipper && $transferFeeSen !== null && $transferFeeSen !== $locked->transfer_fee_sen) {
                $this->changeTransferFee($locked, $transferFeeSen, $by, 'The fee the bank charged');
            }

            $locked->update([
                'status' => WithdrawalStatus::Completed,
                'processed_at' => now(),
                'transferred_on' => $transferredOn,
                'bank_reference' => $bankReference,
                'proof_path' => $path,
            ]);

            if ($isClipper) {
                $this->postClipperPayout($locked, $envelopeId, $by);
            }

            return $locked;
        }));

        if ($isClipper) {
            $clipper = Clipper::query()->find($paid->owner_id);
            $clipper !== null && SendClipperEmailJob::dispatch($clipper->id, ClipperMailCopy::money($clipper->language, 'sent', $paid->amount, $paid->transfer_fee_sen), '/payouts');
        }
        Log::info('Withdrawal payout recorded', ['withdrawal_id' => $paid->id, 'owner_type' => $paid->owner_type, 'amount_sen' => $paid->amount, 'transferred_on' => $transferredOn]);

        return $paid;
    }

    /** Decision 39: the TT fee on a Pending clipper ticket, edited with an audit. */
    public function updateTransferFee(Withdrawal $withdrawal, int $transferFeeSen, AdminUser $by): Withdrawal
    {
        return DB::transaction(function () use ($withdrawal, $transferFeeSen, $by) {
            $locked = Withdrawal::query()->lockForUpdate()->findOrFail($withdrawal->id);
            if ($locked->owner_type !== LedgerOwnerType::Clipper->value || $locked->status !== WithdrawalStatus::Pending) {
                throw ValidationException::withMessages(['transfer_fee_sen' => ['Only a pending clipper payout has an editable transfer fee.']]);
            }
            $this->changeTransferFee($locked, $transferFeeSen, $by, 'Edited before approval');

            return $locked;
        });
    }

    /**
     * S14, W7: with the ledger account locked (the clawback's lock), recompute what the clipper
     * can be paid at the ticket's own cut-off. Smaller: shrink, audited. Below the minimum:
     * reject and commit (a throw would roll the reject back). Returns whether to go on.
     */
    private function replanClipperTicket(Withdrawal $locked, AdminUser $admin): bool
    {
        LedgerAccount::query()->where('owner_type', $locked->owner_type)->where('owner_id', $locked->owner_id)->lockForUpdate()->firstOrFail();

        $available = $this->clipperPayouts->amounts($locked->owner_id, ClipperPayoutService::cutoff($locked->payout_period))['amount'];
        if ($available >= $locked->amount) {
            return true;
        }

        $min = ClipperPayoutService::terms($locked->bank_country)['min'];
        if ($available < $min) {
            $locked->update([
                'status' => WithdrawalStatus::Rejected,
                'approved_by' => $admin->id,
                'admin_note' => sprintf('Rejected at approval: only RM%s can be paid now (reversals or clips sent to review since the ticket opened), below the RM%s minimum. It rolls into a later month.', number_format($available / 100, 2), number_format($min / 100, 2)),
            ]);

            return false;
        }

        // The fee was below the payout when set; a smaller payout must still clear it (security
        // review 2026-12-06). A throw here rolls the approval back: the admin corrects the fee.
        self::assertFeeBelowPayout($locked->transfer_fee_sen ?? 0, $available);

        WithdrawalChange::query()->create([
            'withdrawal_id' => $locked->id, 'field' => WithdrawalChange::AMOUNT, 'old_value' => $locked->amount, 'new_value' => $available,
            'admin_user_id' => $admin->id, 'reason' => 'Shrunk at approval: reversals or clips sent to review since the ticket opened',
        ]);
        $locked->update(['amount' => $available]);

        return true;
    }

    /** The one check of a clipper ticket's TT fee: never negative, always below what is sent. */
    private static function assertFeeBelowPayout(int $feeSen, int $amountSen): void
    {
        if ($feeSen < 0 || $feeSen >= $amountSen) {
            throw ValidationException::withMessages(['transfer_fee_sen' => [sprintf(
                'The transfer fee must be less than the payout (RM%s). Correct the fee first.',
                number_format($amountSen / 100, 2),
            )]]);
        }
    }

    private function changeTransferFee(Withdrawal $locked, int $feeSen, AdminUser $by, string $reason): void
    {
        if ($locked->bank_country === null || $locked->bank_country === 'MY') {
            throw ValidationException::withMessages(['transfer_fee_sen' => ['A payout to a Malaysian bank has no transfer fee.']]);
        }
        self::assertFeeBelowPayout($feeSen, $locked->amount);

        WithdrawalChange::query()->create([
            'withdrawal_id' => $locked->id, 'field' => WithdrawalChange::TRANSFER_FEE, 'old_value' => $locked->transfer_fee_sen, 'new_value' => $feeSen,
            'admin_user_id' => $by->id, 'reason' => $reason,
        ]);
        $locked->update(['transfer_fee_sen' => $feeSen]);
    }

    /**
     * T7, S16, S18: one Advertising expense of the gross (amount sent + the TT fee the clipper
     * bore), so what left the bank equals the posting and the cash gap stays 0.
     */
    private function postClipperPayout(Withdrawal $paid, int $envelopeId, AdminUser $by): void
    {
        $name = Clipper::query()->whereKey($paid->owner_id)->value('display_name');
        $fee = $paid->transfer_fee_sen > 0 ? sprintf(' (RM%s sent + RM%s TT fee borne by the clipper)', number_format(($paid->amount - $paid->transfer_fee_sen) / 100, 2), number_format($paid->transfer_fee_sen / 100, 2)) : '';

        $this->envelopes->post(
            EnvelopePostingType::Expense,
            [['budget_envelope_id' => $envelopeId, 'amount_sen' => -$paid->amount]],
            $paid->transferred_on->format('Y-m-d'),
            "PekanClip payout #{$paid->id} to {$name}{$fee}",
            $by->id,
            expenseCategory: ExpenseCategory::Advertising,
            referenceNo: "withdrawal:{$paid->id}",
            withdrawalId: $paid->id,
        );
    }

    /** W6: the panel setting; refused loudly while unset (an archived one is refused by post()). */
    private function clipperPayoutEnvelopeId(): int
    {
        return PlatformSettings::current()->clip_payout_envelope_id
            ?? throw ValidationException::withMessages(['envelope' => ['Choose the envelope that pays PekanClip payouts in PekanClip → Settings first.']]);
    }
}
