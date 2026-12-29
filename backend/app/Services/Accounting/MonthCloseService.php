<?php

namespace App\Services\Accounting;

use App\Models\AccountingPeriodClose;
use App\Models\BudgetEnvelope;
use App\Models\CashAccount;
use App\Models\GatewayPayout;
use App\Models\PaymentSettlement;
use App\Services\Backup\BackupFailureAlerter;
use App\Services\Campaign\CampaignFeeSchedule;
use App\Services\Fulfillment\LateFailureReopenService;
use App\Services\Rebate\RebateMonthService;
use App\Services\Voucher\VoucherCosts;
use App\Support\MalaysiaTime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * ADR-083 2026-10-10 addendum, decisions 9–14 — the month close, on the
 * Monthly Summary page. The only writer of `accounting_period_closes` and of
 * `profit_allocation` postings.
 *
 * A close allocates the month's operating profit exactly (decision 10), plus
 * the drift of every earlier closed month since it was closed (decision 12:
 * a past close is never rewritten; its difference is carried forward), and
 * snapshots the cash equation (decision 13). Months close in order, once
 * ended in KL time. Only the latest close can be reopened.
 */
final class MonthCloseService
{
    /** Decision 9: LWF GROUP SDN BHD's first month, by the founder's choice. */
    public const FIRST_PERIOD = '2026-09-01';

    /** Decision 13: a gap above RM1 needs a written note (it never blocks). */
    public const GAP_NOTE_THRESHOLD_SEN = 100;

    public function __construct(
        private readonly MonthlyAccountingSummaryService $summary,
        private readonly CashPositionService $position,
        private readonly BudgetEnvelopeService $envelopes,
        private readonly RebateMonthService $rebates,
        private readonly CampaignFeeSchedule $campaignFees,
        private readonly AccountingEvidenceService $evidence,
        private readonly MonthEndPackService $packs,
        private readonly VoucherCosts $vouchers,
        private readonly CloseJournal $journal,
        private readonly GatewayPayoutSyncService $payouts,
        private readonly SettlementCoverage $coverage,
    ) {}

    /**
     * @param  bool  $returnExpired  false for a reader that must not write (the Overview, the agents' tool)
     * @return array<string, mixed>
     */
    public function preview(int $year, int $month, bool $returnExpired = true): array
    {
        $close = $this->activeClose($year, $month);
        // ADR-153 decision 6: before anything is read, so the preview and the close see the same position.
        // ADR-083 2026-12-07 addendum, decision 9: a voucher the sweep can't return is a warning here, never a
        // broken page; the close sweeps again and refuses (closeBlocker()).
        $warnings = [];
        if ($close === null && $returnExpired) {
            try {
                $this->vouchers->sweepExpired();
            } catch (ValidationException $e) {
                $warnings[] = collect($e->errors())->flatten()->first() ?? $e->getMessage();
                Log::warning('Month close preview: expired voucher sweep failed', ['period' => sprintf('%04d-%02d', $year, $month), 'error' => $e->getMessage()]);
            }
        }
        // A reader that can't try the return still says what would stop it.
        if ($close === null && ! $returnExpired && ($uncharged = $this->vouchers->marketing->unchargedBefore(MonthlyAccountingSummaryService::monthBounds($year, $month)[1])) !== null) {
            $warnings[] = $uncharged;
        }
        if ($close === null) {
            array_push($warnings, ...$this->coverage->lateWarnings($year, $month));
        }
        $lines = $this->summary->forPeriod($year, $month);
        // Decision 3 of the 2026-11-25 Monthly Summary speed addendum: stored figures, not a recompute per earlier month.
        [$prior, $priorCheckedAt] = $close === null ? $this->priorAdjustment($year, $month, live: false) : [$close->prior_adjustment_sen, null];
        $allocate = $close?->allocated_sen ?? $lines['operating_profit_sen'] + $prior;
        $expenses = $this->summary->envelopeExpensesByCategory($year, $month);
        // ADR-083 2026-11-25 addendum, decision 5: listed for a closed month too, where late proof is still welcome.
        $proofGaps = $this->evidence->gapsFor($year, $month);
        $net = MonthlyAccountingSummaryService::netProfit($lines);

        return [
            'period' => sprintf('%04d-%02d', $year, $month),
            'label' => self::label($year, $month),
            // One forPeriod() per page: the journal lines travel with the close.
            'lines' => $lines,
            // ADR-083 2026-12-07 addendum, decisions 5 and 10: the page draws these; it adds nothing up itself.
            'line_sections' => MonthlyAccountingSummaryService::SECTIONS,
            'profit_terms' => MonthlyAccountingSummaryService::PROFIT_TERMS,
            'detail_of' => MonthlyAccountingSummaryService::DETAIL_OF,
            'revenue_sen' => MonthlyAccountingSummaryService::revenueSen($lines),
            'warnings' => $warnings,
            'blocked_reason' => $close === null ? $this->blockedReason($year, $month, $proofGaps) : null,
            'proof_gaps' => $proofGaps,
            // ADR-022 2026-12-10 addendum, decision 12: the payouts the close waits for, each linked on the page.
            'payouts_to_record' => $close === null ? $this->payoutsToRecord($year, $month) : [],
            'operating_profit_sen' => $lines['operating_profit_sen'],
            'prior_adjustment_sen' => $prior,
            // When the earlier months' figures were last checked; null when any was computed now.
            'prior_checked_at' => $priorCheckedAt?->toIso8601String(),
            'allocate_sen' => $allocate,
            'envelope_expenses' => collect($expenses)->map(fn (int $sen, string $category) => ['category' => $category, 'label' => ExpenseCategory::from($category)->label(), 'amount_sen' => $sen])->values(),
            // ADR-118 V13: KOL fees count in their month of service, from the schedule, not by payment date.
            'kol_fees_accrued_sen' => $lines['kol_fees_accrued_sen'],
            // ADR-148 S17: PekanClip credits are an advertising cost of their month, like KOL fees.
            'clip_fees_accrued_sen' => $lines['clip_fees_accrued_sen'],
            // W9: the one total of costs after operating profit, so the panel shows it rather than adding its own.
            'expenses_after_profit_sen' => $lines['operating_profit_sen'] - $net,
            'net_sen' => $net,
            'position' => $position = $close?->equation ?? $this->position->asOf($year, $month, $allocate),
            // ADR-083 2026-12-29 addendum, decision 2: the part of the gap that is new is what reaches the profit and loss.
            'previous_gap_sen' => $previousGap = $this->previousGapSen($year, $month),
            // ADR-022 2026-12-04 addendum, decision 24: the Cash Equation table renders whatever assets the position has, with these labels.
            'asset_labels' => collect(array_keys($position['assets'] ?? []))->mapWithKeys(fn (string $key) => [$key => MonthEndPackLabels::position($key)]),
            'figures_key' => $close === null ? self::figuresKey($lines, $position, $allocate, $previousGap) : null,
            'close' => $close === null ? null : [
                'id' => $close->id,
                'operating_profit_sen' => $close->operating_profit_sen,
                // Decision 12: how far the live figure has moved since the close; carried into the next close.
                'drift_sen' => $lines['operating_profit_sen'] - $close->operating_profit_sen,
                'cash_balances' => $close->cash_balances,
                'gap_sen' => $close->gap_sen,
                'gap_note' => $close->gap_note,
                'closed_by' => $close->closedBy?->name,
                'closed_at' => $close->created_at->toIso8601String(),
                'can_reopen' => ! AccountingPeriodClose::query()->active()->where('period_month', '>', $close->period_month)->exists(),
                'pack' => $this->packs->latestFor($close),
            ],
            'envelopes' => BudgetEnvelope::query()->where('is_active', true)->orderBy('id')->get(['id', 'name']),
            'cash_accounts' => CashAccount::query()->where('is_active', true)->orderBy('id')->get(['id', 'name']),
        ];
    }

    /**
     * @param  list<array{budget_envelope_id: int, amount_sen: int}>  $allocationLines  must sum to the amount to allocate
     * @param  list<array{cash_account_id: int, balance_sen: int}>  $cashBalances  one per active cash account
     * @param  ?string  $figuresKey  the `figures_key` of the preview this close was decided on
     * @param  ?callable(AccountingPeriodClose): void  $last  runs last in the transaction; what it throws undoes the close
     */
    public function close(int $year, int $month, array $allocationLines, array $cashBalances, ?string $gapNote, int $adminUserId, ?string $figuresKey = null, ?callable $last = null): AccountingPeriodClose
    {
        // ADR-153 decision 6: outside the close's envelope lock, which must never be held while a voucher is locked.
        $this->vouchers->sweepExpired();

        // ADR-022 2026-12-10 addendum, decision 4: every synced gateway's payouts read now, not at the last
        // daily run, so a forgotten Sync now or a silently failing job can't reach the books.
        try {
            $this->payouts->syncAll();
        } catch (\Throwable $e) {
            report($e);
            $this->reject('period', 'The gateway payouts could not be read, so the month cannot close yet: '.$e->getMessage());
        }

        return DB::transaction(function () use ($year, $month, $allocationLines, $cashBalances, $gapNote, $adminUserId, $figuresKey, $last) {
            // ADR-083 2026-12-29 addendum, decision 3: every write dated in a month waits for this, or this for it.
            AccountingPeriod::lockForClose();
            // Serialises with every envelope posting, so a double-clicked close can't pass the checks twice.
            BudgetEnvelope::query()->lockForUpdate()->get();

            if (($reason = $this->blockedReason($year, $month)) !== null) {
                $this->reject('period', $reason);
            }

            // Always recomputed: the allocation must total the live figure to the sen.
            [$lines, [$prior]] = $this->summary->together(fn () => [$this->summary->forPeriod($year, $month), $this->priorAdjustment($year, $month, live: true)]);
            $allocate = $lines['operating_profit_sen'] + $prior;

            $allocated = array_sum(array_map(fn (array $l) => (int) $l['amount_sen'], $allocationLines));
            if ($allocated !== $allocate) {
                $this->reject('lines', sprintf('The allocation must total exactly RM%s; these lines total RM%s.', self::rm($allocate), self::rm($allocated)));
            }

            $balances = $this->cashBalances($cashBalances);
            $position = $this->position->asOf($year, $month, $allocate);
            $previousGap = $this->previousGapSen($year, $month);
            // ADR-083 2026-12-29 addendum, decision 16: what is closed is what was shown, also after a wait in the queue.
            if ($figuresKey !== null && ! hash_equals(self::figuresKey($lines, $position, $allocate, $previousGap), $figuresKey)) {
                $this->reject('period', 'The figures changed after this page was read, so nothing was closed. Check them again, then close.');
            }
            $cashTotal = array_sum(array_column($balances, 'balance_sen'));
            $gap = CashPositionService::gapSen($position, $cashTotal);
            $gapNote = $gapNote !== null && trim($gapNote) !== '' ? trim($gapNote) : null;

            if (abs($gap) > self::GAP_NOTE_THRESHOLD_SEN && $gapNote === null) {
                $this->reject('gap_note', sprintf('Assets and claims differ by RM%s. Write down why before closing.', self::rm($gap)));
            }
            // ADR-083 2026-12-29 addendum, decision 2: a new difference can cancel an old one and still move the profit.
            $newGap = $gap - $previousGap;
            if (abs($newGap) > self::GAP_NOTE_THRESHOLD_SEN && $gapNote === null) {
                $this->reject('gap_note', sprintf('The gap moved by RM%s since the last close, and that goes into this month\'s profit. Write down why before closing.', self::rm($newGap)));
            }

            $posting = $allocate === 0 ? null : $this->envelopes->post(
                EnvelopePostingType::ProfitAllocation,
                $allocationLines,
                Carbon::create($year, $month, 1)->endOfMonth()->toDateString(),
                'Month close — '.self::label($year, $month),
                $adminUserId,
            );

            // ADR-083 2026-11-25 addendum, decision 3: the rows behind each figure, read now that the
            // allocation is posted. They must add up to the figures just checked; if they ever don't,
            // nothing is saved rather than a close whose listing disagrees with its own totals.
            $frozen = $this->position->lines($year, $month);
            if ($frozen['position']['assets'] !== $position['assets'] || $frozen['position']['claims'] !== $position['claims']) {
                throw new \LogicException("Month close {$year}-{$month}: the frozen position rows don't add up to the position. Nothing was saved.");
            }

            $close = AccountingPeriodClose::query()->create([
                'period_month' => Carbon::create($year, $month, 1)->toDateString(),
                'operating_profit_sen' => $lines['operating_profit_sen'],
                'live_operating_profit_sen' => $lines['operating_profit_sen'],
                'live_checked_at' => now(),
                'prior_adjustment_sen' => $prior,
                'allocated_sen' => $allocate,
                'budget_envelope_posting_id' => $posting?->id,
                'profit_lines' => $lines,
                'cash_balances' => $balances,
                'equation' => [...$position, 'cash_accounts_sen' => $cashTotal, 'gap_sen' => $gap],
                'position_lines' => $frozen['lines'],
                'gap_sen' => $gap,
                'gap_note' => $gapNote,
                'closed_by' => $adminUserId,
            ]);

            // ADR-083 2026-12-09 addendum, decisions 5 and 28: the accountant's journal, frozen with the close; refuses it when the journal misses a figure.
            $this->journal->freeze($close);

            // ADR-118 V30: the KOL statements are frozen with the close, from the same figures `profit_lines` just read.
            $this->campaignFees->freezeMonth($close);

            // ADR-083 2026-11-25 addendum, decision 1: the accountant's pack, built once this commits.
            $this->packs->request($close, 'Month closed');

            if ($last !== null) {
                $last($close);
            }

            return $close;
        });
    }

    /** Decision 12: voids the latest close and its allocation; the month can then be closed again. */
    public function reopen(AccountingPeriodClose $close, string $reason, int $adminUserId): AccountingPeriodClose
    {
        return DB::transaction(function () use ($close, $reason, $adminUserId) {
            AccountingPeriod::lockForClose();
            BudgetEnvelope::query()->lockForUpdate()->get();
            $locked = AccountingPeriodClose::query()->whereKey($close->id)->lockForUpdate()->firstOrFail();

            if ($locked->voided_at !== null) {
                $this->reject('close', 'This month close has already been reopened.');
            }
            if (AccountingPeriodClose::query()->active()->where('period_month', '>', $locked->period_month)->exists()) {
                $this->reject('close', 'Only the latest month close can be reopened — reopen the later month first.');
            }

            if ($locked->posting !== null) {
                $this->envelopes->void($locked->posting, "Month close reopened: {$reason}", $adminUserId, reopeningClose: true);
            }

            // ADR-118 V30 (Q17): its KOL statements go with it; the re-close freezes new ones.
            $this->campaignFees->voidMonth($locked);
            $this->packs->voidFor($locked);
            $locked->update(['voided_at' => now(), 'voided_by' => $adminUserId, 'void_reason' => $reason]);

            return $locked;
        });
    }

    /**
     * Why this month can't be closed now, or null when it can.
     *
     * @param  ?list<array<string, mixed>>  $proofGaps  already computed by the caller, or null to compute here
     */
    private function blockedReason(int $year, int $month, ?array $proofGaps = null): ?string
    {
        $start = Carbon::create($year, $month, 1)->toDateString();

        if ($start < self::FIRST_PERIOD) {
            return 'Month closes start from '.Carbon::parse(self::FIRST_PERIOD)->format('F Y').'.';
        }
        if (Carbon::now(MalaysiaTime::TIMEZONE)->toDateString() < Carbon::create($year, $month, 1)->addMonthNoOverflow()->toDateString()) {
            return self::label($year, $month).' has not ended yet (Kuala Lumpur time).';
        }
        if ($this->activeClose($year, $month) !== null) {
            return self::label($year, $month).' is already closed.';
        }

        $previous = Carbon::create($year, $month, 1)->subMonthNoOverflow();
        if ($previous->toDateString() >= self::FIRST_PERIOD && $this->activeClose($previous->year, $previous->month) === null) {
            return 'Close '.self::label($previous->year, $previous->month).' first.';
        }

        // ADR-153 decision 6: every marketing voucher charged, every expired one's balance returned.
        if (($vouchers = $this->vouchers->marketing->closeBlocker($year, $month)) !== null) {
            return $vouchers;
        }

        // ADR-139 decision 23: the month's rebate figures must be final before it closes.
        if (($rebates = $this->rebates->closeBlocker($year, $month)) !== null) {
            return $rebates;
        }

        // ADR-102 2026-12-01 combo addendum, decision C6: a reopened order delivered again later would move
        // this month's revenue after the close, so it is resolved (resent or compensated) first.
        $reopened = LateFailureReopenService::unresolvedRecognisedBefore(Carbon::create($year, $month, 1, 0, 0, 0, MalaysiaTime::TIMEZONE)->addMonthNoOverflow()->utc());
        if ($reopened->isNotEmpty()) {
            return 'Resend or compensate the reopened order'.($reopened->count() > 1 ? 's' : '').' first: '.$reopened->implode(', ').'.';
        }

        // ADR-022 2026-12-11 Curlec addendum, decision 19: a gateway that took payments by the month's end
        // and whose settlements nothing can read yet would leave its money in transit while the bank has it.
        $monthEndExclusive = Carbon::create($year, $month, 1, 0, 0, 0, MalaysiaTime::TIMEZONE)->addMonthNoOverflow()->utc();
        if (($unreadable = $this->payouts->unreadableBefore($monthEndExclusive)) !== []) {
            return implode(' ', array_map(fn (string $g, int $n) => sprintf('%s settlements cannot be read yet (%d paid payment%s by the end of %s): its settlement sync must be built and configured first.', MonthEndPackLabels::gatewayName($g), $n, $n === 1 ? '' : 's', self::label($year, $month)), array_keys($unreadable), $unreadable));
        }

        // ADR-022 2026-12-10 addendum, decision 4a: every payout created in the month or before is recorded.
        if (($payouts = $this->payoutsToRecord($year, $month)) !== []) {
            return sprintf('%d gateway payout%s created by the end of %s %s not recorded yet: %s. Confirm the bank date of each near the month end, or see why it is waiting, in the list below.', count($payouts), count($payouts) === 1 ? '' : 's', self::label($year, $month), count($payouts) === 1 ? 'is' : 'are', implode(', ', array_map(fn (array $p) => $p['label'], $payouts)));
        }

        // ADR-083 2026-12-29 addendum, decision 1: nor over days whose settlement file was never uploaded.
        if (($uncovered = $this->coverage->closeBlocker($year, $month)) !== null) {
            return $uncovered;
        }

        // Decision 4b: a settlement dated in the month that doesn't reconcile is accepted, with a note, first.
        $monthStart = Carbon::create($year, $month, 1)->toDateString();
        $monthEnd = Carbon::create($year, $month, 1)->endOfMonth()->toDateString();
        $variances = PaymentSettlement::query()->where('status', 'variance')->where('date_from', '<=', $monthEnd)->where('date_to', '>=', $monthStart)->orderBy('id')->pluck('id');
        if ($variances->isNotEmpty()) {
            return 'Accept, with a note, each payment settlement that does not reconcile: '.$variances->map(fn (int $id) => "#{$id}")->implode(', ').'.';
        }

        // ADR-083 2026-11-25 addendum, decision 5: every record that moved real money has its proof or a written reason.
        // No list given (the close itself): ask R2 for every file, not what the page remembered.
        $gaps = $proofGaps ?? $this->evidence->gapsFor($year, $month, fresh: true);
        if ($gaps === []) {
            return null;
        }
        $names = implode(', ', array_map(fn (array $g) => sprintf('%s %s (%s)', $g['subject_label'], $g['subject_type'] === EvidenceSubject::BankStatement->value ? 'of '.$g['description'] : "#{$g['subject_id']}", $g['problem'] === 'file_missing' ? 'file missing' : 'no proof'), $gaps));

        return sprintf('%d money record%s in %s %s no proof: %s. Attach the receipt or statement, or write why there is none, under Proof for every money record.', count($gaps), count($gaps) === 1 ? '' : 's', self::label($year, $month), count($gaps) === 1 ? 'has' : 'have', $names);
    }

    /**
     * Decision 4a's list: payouts created by the month's end (KL) and not recorded.
     *
     * @return list<array{id: int, gateway: string, external_id: string, amount_sen: ?int, status: string, arrival_date: ?string, needs_bank_date: bool, unrecordable_reason: ?string, label: string}>
     */
    private function payoutsToRecord(int $year, int $month): array
    {
        $toExclusive = Carbon::create($year, $month, 1, 0, 0, 0, MalaysiaTime::TIMEZONE)->addMonthNoOverflow();

        return $this->payouts->unrecordedBefore($toExclusive)->map(fn (GatewayPayout $p) => [
            'id' => $p->id,
            'gateway' => $p->gateway,
            'external_id' => $p->external_id,
            'amount_sen' => $p->amount_sen,
            'status' => $p->status,
            'arrival_date' => $p->arrival_date?->toDateString(),
            'needs_bank_date' => GatewayPayoutSyncService::needsBankDate($p),
            'unrecordable_reason' => $p->unrecordable_reason,
            'label' => sprintf('%s RM%s (arrival %s)', MonthEndPackLabels::gatewayName($p->gateway), number_format(($p->amount_sen ?? 0) / 100, 2), $p->arrival_date?->toDateString() ?? 'unknown'),
        ])->values()->all();
    }

    /**
     * Decision 12: every earlier closed month's live operating profit, minus
     * what was allocated for it (its own figure plus the adjustment it
     * carried), so the allocations always add up to the live total.
     * `live` recomputes each month (the close); otherwise each month's
     * figure stored by checkClosedMonths() is read, live only where none is
     * stored yet. Returns the oldest check time, null if any was computed.
     *
     * @return array{0: int, 1: ?Carbon}
     */
    private function priorAdjustment(int $year, int $month, bool $live): array
    {
        $closes = AccountingPeriodClose::query()
            ->active()
            ->where('period_month', '<', Carbon::create($year, $month, 1)->toDateString())
            // Not the whole row: a close also keeps every line behind its position, megabytes each.
            ->get(['id', 'period_month', 'allocated_sen', 'live_operating_profit_sen', 'live_checked_at']);
        $computed = $live || $closes->contains(fn (AccountingPeriodClose $c) => $c->live_operating_profit_sen === null);
        $sum = (int) $closes->sum(fn (AccountingPeriodClose $c) => (! $live && $c->live_operating_profit_sen !== null
            ? $c->live_operating_profit_sen
            : $this->liveOperatingProfit($c)) - $c->allocated_sen);

        return [$sum, $computed ? null : $closes->min('live_checked_at')];
    }

    /**
     * ADR-127 decision 3's alert, and the figures the preview reads (decision
     * 3 of the 2026-11-25 Monthly Summary speed addendum). Nightly: recompute
     * every active close's operating profit, store it, and email when it
     * moved since the last check (the close itself on the first check).
     * A closed month should never move, so any alert is a bug to find.
     */
    public function checkClosedMonths(): int
    {
        $moved = [];
        $closes = AccountingPeriodClose::query()->active()->orderBy('period_month')->get(['id', 'period_month', 'operating_profit_sen', 'live_operating_profit_sen']);

        $figures = $this->summary->together(fn () => $closes->mapWithKeys(fn (AccountingPeriodClose $c) => [$c->id => $this->liveOperatingProfit($c)]));

        foreach ($closes as $close) {
            $live = $figures[$close->id];
            $before = $close->live_operating_profit_sen ?? $close->operating_profit_sen;
            AccountingPeriodClose::query()->whereKey($close->id)->whereNull('voided_at')
                ->update(['live_operating_profit_sen' => $live, 'live_checked_at' => now()]);

            if ($live !== $before) {
                $moved[] = sprintf('%s: operating profit moved from RM%s to RM%s (now RM%s from its close).', self::label($close->period_month->year, $close->period_month->month), self::rm($before), self::rm($live), self::rm($live - $close->operating_profit_sen));
            }
        }

        if ($moved !== []) {
            app(BackupFailureAlerter::class)->alert(
                'Closed month moved',
                implode("\n", $moved).' A closed month should not change (ADR-127 decision 3): find the write that landed in it. The next close carries the difference.',
                'Accounting',
            );
        }

        return $closes->count();
    }

    private function liveOperatingProfit(AccountingPeriodClose $close): int
    {
        return $this->summary->profitLines(...MonthlyAccountingSummaryService::monthBounds($close->period_month->year, $close->period_month->month))['operating_profit_sen'];
    }

    /**
     * @param  list<array{cash_account_id: int, balance_sen: int}>  $input
     * @return list<array{cash_account_id: int, name: string, balance_sen: int}>
     */
    private function cashBalances(array $input): array
    {
        $given = collect($input)->keyBy(fn (array $b) => (int) $b['cash_account_id']);
        $accounts = CashAccount::query()->where('is_active', true)->orderBy('id')->get();

        if ($given->count() !== count($input) || $given->keys()->sort()->values()->all() !== $accounts->pluck('id')->sort()->values()->all()) {
            $this->reject('cash_balances', 'Enter one balance for every active cash account.');
        }

        return $accounts->map(fn (CashAccount $a) => [
            'cash_account_id' => $a->id,
            'name' => $a->name,
            'balance_sen' => (int) $given[$a->id]['balance_sen'],
        ])->all();
    }

    /** The gap the latest earlier close carries; 0 before the first. The accountant's journal posts the change from it. */
    private function previousGapSen(int $year, int $month): int
    {
        return (int) AccountingPeriodClose::query()->active()->where('period_month', '<', Carbon::create($year, $month, 1)->toDateString())->orderByDesc('period_month')->value('gap_sen');
    }

    /**
     * One mark for every figure a close stands on: the profit terms, the
     * position and the gap it carries on from. Not the drift of earlier months:
     * the preview reads the nightly figure, and the allocation check compares
     * the live one to the sen.
     *
     * @param  array<string, int>  $lines
     * @param  array{assets: array<string, int>, claims: array<string, int>}  $position
     */
    private static function figuresKey(array $lines, array $position, int $allocate, int $previousGap): string
    {
        $terms = array_intersect_key($lines, ['operating_profit_sen' => 0] + MonthlyAccountingSummaryService::PROFIT_TERMS + MonthlyAccountingSummaryService::AFTER_PROFIT_TERMS);
        $claims = $position['claims'];
        // The position counts the allocation as posted; its drift part is checked apart.
        $claims['envelopes_sen'] -= $allocate;
        $assets = $position['assets'];
        ksort($terms);
        ksort($assets);
        ksort($claims);

        return sha1((string) json_encode([$terms, $assets, $claims, $previousGap]));
    }

    private function activeClose(int $year, int $month): ?AccountingPeriodClose
    {
        return AccountingPeriodClose::query()->active()->whereDate('period_month', Carbon::create($year, $month, 1)->toDateString())->first();
    }

    private static function label(int $year, int $month): string
    {
        return Carbon::create($year, $month, 1)->format('F Y');
    }

    private static function rm(int $sen): string
    {
        return number_format($sen / 100, 2);
    }

    private function reject(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => [$message]]);
    }
}
