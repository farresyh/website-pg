<?php

namespace App\Services\Accounting;

use App\Models\BudgetEnvelope;
use App\Models\BudgetEnvelopeEntry;
use App\Models\BudgetEnvelopePosting;
use App\Models\Campaign;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * ADR-083 Envelope Ledger, reshaped by the 2026-10-10 addendum (decisions
 * 2–8): the sole writer of `budget_envelope_postings` and their lines.
 * `post()` records one action and enforces its type's invariants;
 * `void()` is the only correction path (a reversal posting, never an edit).
 * An envelope is an allocation, never a location (decision 1): supplier
 * top-ups and CHIP payouts never come through here.
 */
final class BudgetEnvelopeService
{
    /**
     * @param  list<array{budget_envelope_id: int, amount_sen: int}>  $lines  signed — positive into the envelope, negative out
     */
    public function post(
        EnvelopePostingType $type,
        array $lines,
        string $transactionDate,
        string $description,
        ?int $adminUserId,
        ?PaidFrom $counterparty = null,
        ?FundType $fundType = null,
        ?ExpenseCategory $expenseCategory = null,
        ?string $referenceNo = null,
        ?UploadedFile $receipt = null,
        // ADR-118 V12: a KOL fee payment names its campaign (Advertising only).
        ?int $campaignId = null,
        // ADR-148 decision 41, S15: a clipper payout's expense names its withdrawal, never a campaign.
        ?int $withdrawalId = null,
        // ADR-153 decision 5: a marketing voucher posting names its voucher and is written at most once per key.
        ?int $voucherId = null,
        ?string $idempotencyKey = null,
        // ADR-083 2026-12-29 addendum, decision 6: why this is a second payment, not the same one typed twice.
        ?string $duplicateReason = null,
    ): BudgetEnvelopePosting {
        $lines = array_map(fn (array $l) => ['budget_envelope_id' => (int) $l['budget_envelope_id'], 'amount_sen' => (int) $l['amount_sen']], $lines);
        $this->assertHeader($type, $counterparty, $fundType, $expenseCategory);
        $this->assertCampaign($type, $expenseCategory, $campaignId);
        if ($withdrawalId !== null && ($type !== EnvelopePostingType::Expense || $expenseCategory !== ExpenseCategory::Advertising || $campaignId !== null)) {
            $this->reject('withdrawal_id', 'A payout is an Advertising expense with no campaign.');
        }
        $isVoucher = $type === EnvelopePostingType::MarketingVoucher;
        if ($isVoucher !== ($voucherId !== null) || ($isVoucher && $idempotencyKey === null)) {
            $this->reject('type', 'A marketing voucher posting is written by the voucher itself, with its voucher and key.');
        }
        $this->assertLines($type, $lines);

        return AccountingFileStore::storeThen($receipt, config('filesystems.accounting_disk'), 'accounting/budget-envelopes', $transactionDate,
            fn (?string $receiptPath) => DB::transaction(function () use ($type, $lines, $transactionDate, $description, $adminUserId, $counterparty, $fundType, $expenseCategory, $referenceNo, $receiptPath, $campaignId, $withdrawalId, $voucherId, $idempotencyKey, $duplicateReason, $isVoucher) {
                // A month close posts its own allocation while the month is still open, so this never blocks it.
                AccountingPeriod::assertOpen($transactionDate, 'transaction_date');
                $envelopes = $this->lockEnvelopes();

                // Under the global envelope lock, so a retry or a racing sweep finds the first write.
                $sent = [$type, $transactionDate, $description, $counterparty, $fundType, $expenseCategory, $referenceNo, $campaignId, $voucherId, $lines];
                $existing = PaymentRecordGuard::replay(BudgetEnvelopePosting::class, $idempotencyKey, $receiptPath, fn (BudgetEnvelopePosting $p) => $isVoucher || $sent === [
                    $p->type, $p->transaction_date->toDateString(), $p->description, $p->counterparty, $p->fund_type, $p->expense_category, $p->reference_no, $p->campaign_id, $p->voucher_id,
                    $p->lines->map(fn (BudgetEnvelopeEntry $l) => ['budget_envelope_id' => $l->budget_envelope_id, 'amount_sen' => $l->amount_sen])->all(),
                ], 'posting');
                if ($existing !== null) {
                    return $existing->load('lines');
                }

                foreach ($lines as $line) {
                    if (! ($envelopes->get($line['budget_envelope_id'])?->is_active ?? false)) {
                        $this->reject('lines', 'An archived envelope cannot take a new posting — reactivate it first.');
                    }
                }

                $amount = $this->headerAmount($type, $lines);

                if ($type === EnvelopePostingType::Repayment) {
                    $owed = $this->loanBalanceSen($counterparty);
                    if ($amount > $owed) {
                        $this->reject('lines', sprintf('This repays RM%s, but the company only owes %s RM%s.', number_format($amount / 100, 2), $counterparty->label(), number_format($owed / 100, 2)));
                    }
                }

                // A payout has its own once-only record, the withdrawal.
                $duplicateReason = ! $type->movesRealMoney() || $withdrawalId !== null ? null : PaymentRecordGuard::reasonFor(
                    $this->livePostings()->where(['type' => $type->value, 'transaction_date' => $transactionDate, 'amount_sen' => $amount, 'counterparty' => $counterparty?->value]),
                    $this->livePostings(),
                    $referenceNo,
                    $duplicateReason,
                    'posting',
                );

                return $this->write($type, $amount, $lines, $transactionDate, $description, $adminUserId, $counterparty, $fundType, $expenseCategory, $referenceNo, $receiptPath, campaignId: $campaignId, withdrawalId: $withdrawalId, voucherId: $voucherId, idempotencyKey: $idempotencyKey, duplicateReason: $duplicateReason);
            }));
    }

    /**
     * Posts the exact negation of every line, dated with the posting it
     * cancels so any date filter nets the pair to zero. The original stays,
     * untouched. A posting is reversed at most once (also a unique index),
     * and a reversal is never itself reversed — re-record the posting instead.
     * A profit allocation belongs to its month close and is voided only by
     * reopening that close (`MonthCloseService::reopen()`).
     */
    public function void(BudgetEnvelopePosting $posting, string $reason, int $adminUserId, bool $reopeningClose = false): BudgetEnvelopePosting
    {
        return DB::transaction(function () use ($posting, $reason, $adminUserId, $reopeningClose) {
            // The reversal is dated with the original, so it would change that month (ADR-127 decision 4). Before the envelopes: AccountingPeriod's lock order.
            if (! $reopeningClose) {
                AccountingPeriod::assertOpen($posting->transaction_date->toDateString(), 'posting');
            }
            $this->lockEnvelopes();
            $locked = BudgetEnvelopePosting::query()->with('lines')->whereKey($posting->id)->lockForUpdate()->firstOrFail();

            if ($locked->type === EnvelopePostingType::ProfitAllocation && ! $reopeningClose) {
                $this->reject('posting', 'A profit allocation belongs to its month close — reopen that month on the Monthly Summary instead.');
            }

            // ADR-153 decision 4: the voucher's own record; it moves only with the voucher.
            if ($locked->type === EnvelopePostingType::MarketingVoucher) {
                $this->reject('posting', "This posting belongs to voucher #{$locked->voucher_id} and moves only with it; it cannot be voided.");
            }

            // ADR-148 S19: voiding it would leave a Completed payout with no cash record.
            if ($locked->withdrawal_id !== null) {
                $this->reject('posting', "This posting belongs to payout #{$locked->withdrawal_id} and is recorded with it; it cannot be voided.");
            }

            if ($locked->reverses_posting_id !== null) {
                $this->reject('posting', 'A void reversal cannot itself be voided — record the posting again instead.');
            }

            if (BudgetEnvelopePosting::query()->where('reverses_posting_id', $locked->id)->exists()) {
                $this->reject('posting', 'This posting has already been voided.');
            }

            if ($this->loanEffect($locked->type, $locked->fund_type, $locked->amount_sen) > 0) {
                $owed = $this->loanBalanceSen($locked->counterparty);
                if ($owed < $locked->amount_sen) {
                    $this->reject('posting', sprintf('Voiding this would leave the company owing %s a negative amount (RM%s owed now) — void the repayment first.', $locked->counterparty->label(), number_format($owed / 100, 2)));
                }
            }

            return $this->write(
                $locked->type,
                -$locked->amount_sen,
                $locked->lines->map(fn (BudgetEnvelopeEntry $l) => ['budget_envelope_id' => $l->budget_envelope_id, 'amount_sen' => -$l->amount_sen])->all(),
                $locked->transaction_date->toDateString(),
                "Void: {$reason} (reversing posting #{$locked->id})",
                $adminUserId,
                $locked->counterparty,
                $locked->fund_type,
                $locked->expense_category,
                null,
                null,
                reversesPostingId: $locked->id,
                voidReason: $reason,
                // ADR-118 V12: the reversal keeps the tag, so the campaign's paid total nets to zero.
                campaignId: $locked->campaign_id,
            );
        });
    }

    /**
     * Decision 7: what the company owes one director, computed from postings,
     * never stored. A reversal carries a negated amount, so it nets itself out.
     */
    public function loanBalanceSen(PaidFrom $director): int
    {
        return (int) BudgetEnvelopePosting::query()
            ->where('counterparty', $director->value)
            ->get(['type', 'fund_type', 'amount_sen'])
            ->sum(fn (BudgetEnvelopePosting $p) => $this->loanEffect($p->type, $p->fund_type, $p->amount_sen));
    }

    /**
     * ADR-083 2026-11-25 addendum, decision 12: each director's account for
     * one KL month, from the same `loanEffect()` the balance uses, dated by
     * `transaction_date` (a void is dated with its original, so it nets).
     * closing = opening + loans_in + paid_on_behalf − repaid. Share capital
     * and distributions are equity, shown beside it, never in the balance.
     *
     * @return list<array{director: string, opening_sen: int, loans_in_sen: int, paid_on_behalf_sen: int, repaid_sen: int, closing_sen: int, share_capital_sen: int, distributions_sen: int}>
     */
    public function directorAccounts(int $year, int $month): array
    {
        $first = Carbon::create($year, $month, 1)->toDateString();
        $next = Carbon::create($year, $month, 1)->addMonthNoOverflow()->toDateString();

        return array_map(function (PaidFrom $director) use ($first, $next) {
            $postings = BudgetEnvelopePosting::query()->where('counterparty', $director->value)
                ->where('transaction_date', '<', $next)->get(['type', 'fund_type', 'amount_sen', 'transaction_date']);
            $inMonth = $postings->filter(fn (BudgetEnvelopePosting $p) => $p->transaction_date->toDateString() >= $first);
            $effect = fn (BudgetEnvelopePosting $p) => $this->loanEffect($p->type, $p->fund_type, $p->amount_sen);
            $ofType = fn (EnvelopePostingType $type, ?FundType $fund = null) => (int) $inMonth
                ->filter(fn (BudgetEnvelopePosting $p) => $p->type === $type && ($fund === null || $p->fund_type === $fund))->sum('amount_sen');

            $opening = (int) $postings->filter(fn (BudgetEnvelopePosting $p) => $p->transaction_date->toDateString() < $first)->sum($effect);
            $loansIn = $ofType(EnvelopePostingType::Funding, FundType::Loan);
            $paidOnBehalf = $ofType(EnvelopePostingType::DirectorPaidExpense);
            $repaid = $ofType(EnvelopePostingType::Repayment);

            return [
                'director' => $director->label(),
                'opening_sen' => $opening,
                'loans_in_sen' => $loansIn,
                'paid_on_behalf_sen' => $paidOnBehalf,
                'repaid_sen' => $repaid,
                'closing_sen' => $opening + $loansIn + $paidOnBehalf - $repaid,
                'share_capital_sen' => $ofType(EnvelopePostingType::Funding, FundType::ShareCapital),
                'distributions_sen' => $ofType(EnvelopePostingType::Distribution),
            ];
        }, PaidFrom::directors());
    }

    /** @return array<string, int> keyed by director value, every director present */
    public function loanBalances(): array
    {
        return collect(PaidFrom::directors())
            ->mapWithKeys(fn (PaidFrom $d) => [$d->value => $this->loanBalanceSen($d)])
            ->all();
    }

    /**
     * What the company owes each director, labelled: the Envelope Ledger and the Accounting Overview.
     *
     * @return list<array{counterparty: string, label: string, balance_sen: int}>
     */
    public function loanBalanceRows(): array
    {
        return collect($this->loanBalances())
            ->map(fn (int $balance, string $director) => ['counterparty' => $director, 'label' => PaidFrom::from($director)->label(), 'balance_sen' => $balance])
            ->values()
            ->all();
    }

    public function downloadReceipt(BudgetEnvelopePosting $posting)
    {
        if ($posting->receipt_path === null) {
            abort(404);
        }

        return Storage::disk(config('filesystems.accounting_disk'))->download(
            $posting->receipt_path,
            "envelope-posting-{$posting->id}-receipt",
        );
    }

    /** How this posting moves its counterparty's loan balance. */
    private function loanEffect(EnvelopePostingType $type, ?FundType $fundType, int $amountSen): int
    {
        return match (true) {
            $type === EnvelopePostingType::Funding && $fundType === FundType::Loan,
            $type === EnvelopePostingType::DirectorPaidExpense => $amountSen,
            $type === EnvelopePostingType::Repayment => -$amountSen,
            default => 0,
        };
    }

    /**
     * The header's own size: what came in, moved, or went out. Signed only
     * for a profit allocation (a loss month allocates negatively, PR-2) and a
     * marketing voucher posting (− a charge, + a return, ADR-153 decision 4).
     *
     * @param  list<array{budget_envelope_id: int, amount_sen: int}>  $lines
     */
    private function headerAmount(EnvelopePostingType $type, array $lines): int
    {
        $amounts = array_column($lines, 'amount_sen');

        return match ($type) {
            EnvelopePostingType::Funding, EnvelopePostingType::ProfitAllocation, EnvelopePostingType::MarketingVoucher => array_sum($amounts),
            EnvelopePostingType::Transfer, EnvelopePostingType::DirectorPaidExpense => array_sum(array_filter($amounts, fn (int $a) => $a > 0)),
            EnvelopePostingType::Expense, EnvelopePostingType::Repayment, EnvelopePostingType::Distribution => -array_sum($amounts),
        };
    }

    private function assertHeader(EnvelopePostingType $type, ?PaidFrom $counterparty, ?FundType $fundType, ?ExpenseCategory $expenseCategory): void
    {
        if ($type->requiresCounterparty() && $counterparty === null) {
            $this->reject('counterparty', 'Choose the director this belongs to.');
        }
        if (! $type->requiresCounterparty() && $counterparty !== null) {
            $this->reject('counterparty', "A {$type->label()} has no counterparty.");
        }
        if ($counterparty === PaidFrom::CompanyAccount) {
            $this->reject('counterparty', 'The counterparty must be a director, not the company account.');
        }

        $isFunding = $type === EnvelopePostingType::Funding;
        if ($isFunding && $fundType === null) {
            $this->reject('fund_type', 'Choose whether this is a loan or share capital.');
        }
        if (! $isFunding && $fundType !== null) {
            $this->reject('fund_type', 'Only funding has a fund type.');
        }

        if ($type->requiresExpenseCategory() && $expenseCategory === null) {
            $this->reject('expense_category', 'Choose an expense category.');
        }
        if (! $type->requiresExpenseCategory() && $expenseCategory !== null) {
            $this->reject('expense_category', "A {$type->label()} has no expense category.");
        }
    }

    private function assertCampaign(EnvelopePostingType $type, ?ExpenseCategory $expenseCategory, ?int $campaignId): void
    {
        if ($campaignId === null) {
            return;
        }

        if ($expenseCategory !== ExpenseCategory::Advertising || ! in_array($type, [EnvelopePostingType::Expense, EnvelopePostingType::DirectorPaidExpense], true)) {
            $this->reject('campaign_id', 'Only an Advertising expense can be a KOL campaign payment.');
        }

        if (! Campaign::query()->whereKey($campaignId)->exists()) {
            $this->reject('campaign_id', 'That campaign does not exist.');
        }
    }

    /** @param list<array{budget_envelope_id: int, amount_sen: int}> $lines */
    private function assertLines(EnvelopePostingType $type, array $lines): void
    {
        $amounts = array_column($lines, 'amount_sen');
        $envelopeIds = array_column($lines, 'budget_envelope_id');
        $positive = array_filter($amounts, fn (int $a) => $a > 0);
        $negative = array_filter($amounts, fn (int $a) => $a < 0);

        if ($lines === [] || in_array(0, $amounts, true)) {
            $this->reject('lines', 'Every line needs a non-zero amount.');
        }

        // A director-paid expense is the one shape that hits the same envelope twice.
        if ($type !== EnvelopePostingType::DirectorPaidExpense && count(array_unique($envelopeIds)) !== count($envelopeIds)) {
            $this->reject('lines', 'Each envelope can appear only once in a posting.');
        }

        $ok = match ($type) {
            EnvelopePostingType::Funding => count($negative) === 0,
            EnvelopePostingType::ProfitAllocation => true,
            EnvelopePostingType::MarketingVoucher => count($lines) === 1,
            EnvelopePostingType::Transfer => count($lines) >= 2 && $positive !== [] && $negative !== [] && array_sum($amounts) === 0,
            EnvelopePostingType::Expense, EnvelopePostingType::Distribution => count($lines) === 1 && $negative !== [],
            // ADR-083 2026-12-29 addendum, decision 7: one bank debit can repay a director from several envelopes.
            EnvelopePostingType::Repayment => $positive === [],
            EnvelopePostingType::DirectorPaidExpense => count($lines) === 2
                && $envelopeIds[0] === $envelopeIds[1]
                && count($positive) === 1 && count($negative) === 1
                && array_sum($amounts) === 0,
        };

        if (! $ok) {
            $this->reject('lines', match ($type) {
                EnvelopePostingType::Funding => 'Funding only adds money to envelopes.',
                EnvelopePostingType::ProfitAllocation => '',
                EnvelopePostingType::MarketingVoucher => 'A marketing voucher posting moves exactly one envelope.',
                EnvelopePostingType::Transfer => 'A transfer takes money out of at least one envelope and puts the same total into another.',
                EnvelopePostingType::DirectorPaidExpense => 'A director-paid expense is one envelope, the same amount in (the loan) and out (the expense).',
                EnvelopePostingType::Repayment => 'A repayment only takes money out of envelopes.',
                default => "A {$type->label()} takes money out of exactly one envelope.",
            });
        }
    }

    /** Real-money postings that were neither voided nor written to void another. */
    private function livePostings(): Builder
    {
        return BudgetEnvelopePosting::query()
            ->whereIn('type', EnvelopePostingType::realMoney())
            ->whereNull('reverses_posting_id')
            ->whereDoesntHave('reversal');
    }

    /**
     * One global lock over every envelope serialises all postings, so a
     * repayment's "is it within the loan balance" check can't race another
     * posting for the same director.
     *
     * ponytail: global lock — a founder-only screen with a handful of
     * postings a month. Lock per counterparty if this ever becomes busy.
     *
     * @return Collection<int, BudgetEnvelope>
     */
    private function lockEnvelopes(): Collection
    {
        return BudgetEnvelope::query()->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    /** @param list<array{budget_envelope_id: int, amount_sen: int}> $lines */
    private function write(
        EnvelopePostingType $type,
        int $amount,
        array $lines,
        string $transactionDate,
        string $description,
        ?int $adminUserId,
        ?PaidFrom $counterparty,
        ?FundType $fundType,
        ?ExpenseCategory $expenseCategory,
        ?string $referenceNo,
        ?string $receiptPath,
        ?int $reversesPostingId = null,
        ?string $voidReason = null,
        ?int $campaignId = null,
        ?int $withdrawalId = null,
        ?int $voucherId = null,
        ?string $idempotencyKey = null,
        ?string $duplicateReason = null,
    ): BudgetEnvelopePosting {
        $posting = BudgetEnvelopePosting::query()->create([
            'type' => $type->value,
            'amount_sen' => $amount,
            'transaction_date' => $transactionDate,
            'description' => $description,
            'counterparty' => $counterparty?->value,
            'fund_type' => $fundType?->value,
            'expense_category' => $expenseCategory?->value,
            'campaign_id' => $campaignId,
            'withdrawal_id' => $withdrawalId,
            'voucher_id' => $voucherId,
            'idempotency_key' => $idempotencyKey,
            'duplicate_reason' => $duplicateReason,
            'reference_no' => $referenceNo,
            'receipt_path' => $receiptPath,
            'reverses_posting_id' => $reversesPostingId,
            'void_reason' => $voidReason,
            'created_by' => $adminUserId,
        ]);

        foreach ($lines as $line) {
            $posting->lines()->create($line);
        }

        return $posting->load('lines');
    }

    private function reject(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => [$message]]);
    }
}
