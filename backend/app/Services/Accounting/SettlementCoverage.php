<?php

namespace App\Services\Accounting;

use App\Models\PaymentGateway;
use App\Models\PaymentSettlement;
use App\Services\Payment\PaymentGatewayFactory;
use App\Support\MalaysiaTime;
use Carbon\CarbonPeriod;
use Illuminate\Support\Carbon;

/**
 * ADR-083 2026-12-29 addendum, decision 1: tells money really in transit at a
 * month's end from money whose settlement file nobody uploaded.
 *
 * A payment not settled by the month's end may have been paid out on any day
 * from the one it was paid. If an uploaded file covers each of those days and
 * the payment is in none, it is in transit. If one day is uncovered nothing
 * can say so, and the bank may already hold the money the books still count as
 * owed: the same ringgit twice. A day no unsettled payment touches needs no
 * file, so a quiet day never blocks. A gateway read by sync is read by the
 * close itself (`GatewayPayoutSyncService`).
 */
final class SettlementCoverage
{
    public function __construct(
        private readonly PaymentGatewayFactory $gateways,
        private readonly SettlementReconciliationService $settlements,
    ) {}

    /** @return list<array{gateway: string, from: string, to: string, payments: int, net_sen: int}> per gateway: its first and last uncovered day, and the payments they leave unproven */
    public function missingAt(int $year, int $month): array
    {
        [$first, $last, $toExclusive] = self::bounds($year, $month);
        $missing = [];
        foreach ($this->gateways->settlementGateways() as $g) {
            if ($g['settlement_source'] !== 'upload') {
                continue;
            }
            /** @var array<string, array{0: int, 1: int}> $byDay  day paid => payments, net sen */
            $byDay = [];
            foreach ($this->settlements->paidButNotSettledBefore($toExclusive, $g['key']) as $p) {
                [$count, $net] = $byDay[$p['paid_on']] ?? [0, 0];
                $byDay[$p['paid_on']] = [$count + 1, $net + $p['amount_sen'] - $p['fee_sen']];
            }
            if ($byDay === []) {
                continue;
            }
            // Days in months already closed were settled by those closes.
            $since = max($first, min(array_keys($byDay)));
            $uncovered = array_values(array_diff(self::days($since, $last), $this->coveredDays($g['key'], $since, $last)));
            if ($uncovered === []) {
                continue;
            }
            $unproven = array_filter($byDay, fn (string $day) => $day <= end($uncovered), ARRAY_FILTER_USE_KEY);
            $missing[] = [
                'gateway' => $g['key'], 'from' => $uncovered[0], 'to' => end($uncovered), 'payments' => array_sum(array_column($unproven, 0)),
                'net_sen' => array_sum(array_column($unproven, 1)),
            ];
        }

        return $missing;
    }

    /** Why the month can't close, or null. */
    public function closeBlocker(int $year, int $month): ?string
    {
        $reasons = array_map(fn (array $m) => sprintf(
            '%s settlement files do not cover every day from %s to %s, and %d payment%s (RM%s net) may have been paid out then. Upload the files up to at least the day after the month ends: until then the same money can be counted in the bank and as still owed.',
            MonthEndPackLabels::gatewayName($m['gateway']), self::day($m['from']), self::day($m['to']), $m['payments'], $m['payments'] === 1 ? '' : 's', number_format($m['net_sen'] / 100, 2),
        ), $this->missingAt($year, $month));

        return $reasons === [] ? null : implode(' ', $reasons);
    }

    /**
     * Payments the settlements do cover and still don't pay out, older at the
     * month's end than the gateway's own alert days: held, refunded or settled
     * under another reference. Still counted as owed to us, so said out loud.
     *
     * @return list<string>
     */
    public function lateWarnings(int $year, int $month): array
    {
        [, $last, $toExclusive] = self::bounds($year, $month);
        $warnings = [];
        foreach ($this->gateways->settlementGateways() as $g) {
            $before = Carbon::parse($last)->subDays(PaymentGateway::settlementAlertDays($g['key']))->toDateString();
            [$late, $net, $first] = [0, 0, []];
            foreach ($this->settlements->paidButNotSettledBefore($toExclusive, $g['key']) as $p) {
                if ($p['paid_on'] < $before) {
                    $net += $p['amount_sen'] - $p['fee_sen'];
                    if (++$late <= 5) {
                        $first[] = $p['reference'];
                    }
                }
            }
            if ($late > 0) {
                $warnings[] = sprintf('%d %s payment%s made before %s (RM%s net) had not been paid out by the month\'s end: %s%s. Find each in the gateway before counting it as money in transit.',
                    $late, MonthEndPackLabels::gatewayName($g['key']), $late === 1 ? '' : 's', self::day($before),
                    number_format($net / 100, 2),
                    implode(', ', $first), $late > 5 ? ' and '.($late - 5).' more' : '');
            }
        }

        return $warnings;
    }

    /** @return list<string> days inside `$from`..`$to` an uploaded file covers in full */
    private function coveredDays(string $gateway, string $from, string $to): array
    {
        $days = [];
        $files = PaymentSettlement::query()->where('gateway', $gateway)->where('date_to', '>=', $from)->where('date_from', '<=', $to)->get(['date_from', 'date_to', 'created_at']);
        foreach ($files as $file) {
            // A file taken during its last day can miss what settles later that day.
            $lastFull = min($file->date_to->toDateString(), $file->created_at->copy()->setTimezone(MalaysiaTime::TIMEZONE)->subDay()->toDateString());
            array_push($days, ...self::days(max($from, $file->date_from->toDateString()), min($to, $lastFull)));
        }

        return $days;
    }

    /** @return list<string> */
    private static function days(string $from, string $to): array
    {
        return $from > $to ? [] : array_map(fn ($d) => $d->toDateString(), CarbonPeriod::create($from, $to)->toArray());
    }

    /** @return array{0: string, 1: string, 2: Carbon} first day, last day, and the instant the month ends (KL) */
    private static function bounds(int $year, int $month): array
    {
        [, $toExclusive] = MonthlyAccountingSummaryService::monthBounds($year, $month);
        $start = Carbon::create($year, $month, 1);

        return [$start->toDateString(), $start->copy()->endOfMonth()->toDateString(), $toExclusive];
    }

    private static function day(string $day): string
    {
        return Carbon::parse($day)->format('j M Y');
    }
}
