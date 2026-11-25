<?php

namespace App\Services\Rebate;

use App\Models\LedgerEntry;
use App\Models\ResellerRebateLadder;
use App\Models\ResellerRebateMilestone;
use App\Models\ResellerRebateMonth;
use App\Services\Accounting\AccountingLine;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Reseller\WalletEntryType;
use App\Support\MalaysiaTime;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * ADR-139 decisions 20–22 and the accountant addendum (items 2 and 4): the
 * rebate's three accounting figures, read by the Monthly Summary, Reports'
 * profit Bridge and Cash Position. The cash equation balances at every
 * state (decision 21's table):
 *
 *   reached    −x reduction   +x payable
 *   claimed                   −x payable   +x Purchase Balance
 *   expired    +x (reversal)  −x payable
 *   forfeited  +x breakage                 −x Purchase Balance
 *
 * A month is dated by its period (the month it was earned in). A finalised
 * month reads its milestone rows; a month not finalised yet is live, from
 * RebateMonthService::liveTotalSen(), the same function finalise allocates
 * by, so finalising moves nothing.
 */
final class RebateLiability
{
    public function __construct(private readonly RebateMonthService $months) {}

    /**
     * `reseller_rebates_sen`: the revenue reduction of every rebate month
     * whose 1st (KL) falls in the range, less the rows that expired in the
     * range (a reversal in the expiry month; the earned month never moves).
     */
    public function reductionSen(CarbonInterface $from, CarbonInterface $toExclusive): int
    {
        return AccountingLine::sum($this->reductionLines($from, $toExclusive));
    }

    /**
     * The rows behind `reductionSen()`: each milestone of a finalised month
     * in the range (one row for an open month's live total), and each
     * expiry in the range as a negative row.
     *
     * @return list<array{label: string, reference: ?string, amount_sen: int, detail: array<string, mixed>}>
     */
    public function reductionLines(CarbonInterface $from, CarbonInterface $toExclusive): array
    {
        $lines = [];
        foreach ($this->months() as [$start, $finalised]) {
            if ($start->lessThan($from) || $start->greaterThanOrEqualTo($toExclusive)) {
                continue;
            }
            if (! $finalised) {
                $lines[] = AccountingLine::make("Rebate {$start->format('Y-m')} (month not finalised)", 'rebate_month:'.self::period($start),
                    $this->months->liveTotalSen((int) $start->format('Y'), (int) $start->format('n')));

                continue;
            }
            foreach (ResellerRebateMilestone::query()->whereDate('period', self::period($start))->orderBy('id')->get(['id', 'reseller_id', 'amount_sen']) as $m) {
                $lines[] = AccountingLine::make("Rebate {$start->format('Y-m')}, reseller #{$m->reseller_id}", "rebate_milestone:{$m->id}", (int) $m->amount_sen);
            }
        }

        foreach (ResellerRebateMilestone::query()->where('state', ResellerRebateMilestone::EXPIRED)
            ->where('expired_at', '>=', $from)->where('expired_at', '<', $toExclusive)->orderBy('id')->get(['id', 'reseller_id', 'amount_sen']) as $m) {
            $lines[] = AccountingLine::make("Rebate expired, reseller #{$m->reseller_id}", "rebate_milestone:{$m->id}", -(int) $m->amount_sen);
        }

        return $lines;
    }

    /** `reseller_rebate_breakage_sen`: rebate credit already in Purchase Balance, forfeited at closure (the only breakage). */
    public function breakageSen(CarbonInterface $from, CarbonInterface $toExclusive): int
    {
        return AccountingLine::sum($this->breakageLines($from, $toExclusive));
    }

    /** @return list<array{label: string, reference: ?string, amount_sen: int, detail: array<string, mixed>}> */
    public function breakageLines(CarbonInterface $from, CarbonInterface $toExclusive): array
    {
        return LedgerEntry::query()
            ->where('owner_type', LedgerOwnerType::ResellerWallet->value)
            ->where('type', WalletEntryType::RebateForfeit->value)
            ->where('created_at', '>=', $from)->where('created_at', '<', $toExclusive)
            ->orderBy('id')->get(['id', 'owner_id', 'amount'])
            ->map(fn (LedgerEntry $e) => AccountingLine::make("Rebate forfeited at closure, reseller #{$e->owner_id}", "ledger_entry:{$e->id}", -(int) $e->amount))
            ->all();
    }

    /**
     * `reseller_rebates_payable_sen` at an instant: earned (its month has
     * started) and neither claimed nor expired by then. An open month's
     * part is its live total less what was claimed before the instant.
     */
    // ponytail: an open month's live total is entitlement as of now, not as of $asOf. Every reader asks at a
    // month end (Cash Position) and a month cannot close before it is finalised, so this is exact today; an
    // intra-month as-of view would need entitlement at $asOf (2026-11-09 review).
    public function payableSen(CarbonInterface $asOf): int
    {
        return AccountingLine::sum($this->payableLines($asOf));
    }

    /**
     * The rows behind `payableSen()` (ADR-083 2026-11-25 addendum, decision
     * 3): one per milestone of a finalised month, one per open month.
     *
     * @return list<array{label: string, reference: ?string, amount_sen: int, detail: array<string, mixed>}>
     */
    public function payableLines(CarbonInterface $asOf): array
    {
        $lines = [];
        foreach ($this->months() as [$start, $finalised]) {
            if ($start->greaterThanOrEqualTo($asOf)) {
                continue;
            }
            $period = self::period($start);
            $rows = ResellerRebateMilestone::query()->whereDate('period', $period);

            if ($finalised) {
                foreach ($rows
                    ->where(fn ($q) => $q->whereNull('claimed_at')->orWhere('claimed_at', '>=', $asOf))
                    ->where(fn ($q) => $q->whereNull('expired_at')->orWhere('expired_at', '>=', $asOf))
                    ->orderBy('id')->get(['id', 'reseller_id', 'amount_sen']) as $milestone) {
                    $lines[] = AccountingLine::make("Rebate {$start->format('Y-m')}, reseller #{$milestone->reseller_id}", "rebate_milestone:{$milestone->id}", (int) $milestone->amount_sen);
                }

                continue;
            }

            $open = $this->months->liveTotalSen((int) $start->format('Y'), (int) $start->format('n'))
                - (int) $rows->where('state', ResellerRebateMilestone::CLAIMED)->where('claimed_at', '<', $asOf)->sum('amount_sen');
            if ($open !== 0) {
                $lines[] = AccountingLine::make("Rebate {$start->format('Y-m')} (month not finalised)", "rebate_month:{$period}", $open);
            }
        }

        return $lines;
    }

    /**
     * Every month from the first ladder to the current one, as its first KL
     * instant and whether it is finalised.
     *
     * @return list<array{0: CarbonImmutable, 1: bool}>
     */
    private function months(): array
    {
        $first = ResellerRebateLadder::query()->min('effective_from');
        if ($first === null) {
            return [];
        }

        $finalised = ResellerRebateMonth::query()->pluck('period')->map(fn ($p) => self::period(CarbonImmutable::parse($p)))->flip();
        $current = CarbonImmutable::now(MalaysiaTime::TIMEZONE)->startOfMonth();
        $months = [];
        for ($m = CarbonImmutable::parse($first, MalaysiaTime::TIMEZONE)->startOfMonth(); $m->lessThanOrEqualTo($current); $m = $m->addMonthNoOverflow()) {
            $months[] = [$m, $finalised->has(self::period($m))];
        }

        return $months;
    }

    private static function period(CarbonInterface $monthStart): string
    {
        return $monthStart->toDateString();
    }
}
