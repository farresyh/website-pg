<?php

namespace App\Services\Supplier;

use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Services\Accounting\SupplierLedgerEntryType;
use App\Services\Currency\LandedCostRate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * ADR-115 (2026-12-20 addendum): how much a supplier must hold right now.
 * The one rule for "short" and "urgent": the email, the Dashboard chip and
 * briefing, /admin/balance, the MCP status and the daily log all read assess().
 *
 *  - Spend: drawdowns not refunded, per clock hour, for the last 60 days.
 *  - Forecast: the busiest run of `topup_cover_hours` (default 24) hours in
 *    those 60 days, quiet hours counted as zero (decision 1).
 *  - Required: the higher of the admin's floor and forecast × (1 + margin).
 *  - Urgent: the busiest `urgent_cover_hours` (default 6) × (1 + margin).
 *  - Balance: the lower of the polled balance and the funding ledger, when
 *    the ledger is in use.
 */
final class SupplierBufferService
{
    public const HISTORY_HOURS = 60 * 24;

    public const DEFAULT_COVER_HOURS = 24;

    public const DEFAULT_URGENT_HOURS = 6;

    public function __construct(private readonly LandedCostRate $landedCost) {}

    /** Null when nothing is watched: not an API supplier, no balance, or no floor and no spend. */
    public function assess(Supplier $supplier): ?SupplierBuffer
    {
        if (! $supplier->isApiBacked()) {
            return null;
        }

        $balance = $this->balance($supplier);
        if ($balance === null) {
            return null;
        }

        $hour = CarbonImmutable::now('UTC')->startOfHour();
        $hourly = $this->hourlySpend($supplier, $hour);
        $coverHours = $this->hours($supplier, 'topup_cover_hours', self::DEFAULT_COVER_HOURS, self::HISTORY_HOURS);
        $urgentHours = $this->hours($supplier, 'urgent_cover_hours', self::DEFAULT_URGENT_HOURS, $coverHours);

        $firstHour = $hour->subHours(self::HISTORY_HOURS - 1);
        [$forecast, $from] = $this->busiest($hourly, $coverHours, $firstHour);
        [$urgentForecast] = $this->busiest($hourly, $urgentHours, $firstHour);

        $floor = $this->number($supplier, 'low_balance_threshold');
        if ($floor === null && $forecast <= 0) {
            return null;
        }

        $factor = 1 + max(0.0, $this->number($supplier, 'buffer_margin_pct') ?? 0.0) / 100;
        $required = max($floor ?? 0.0, $forecast * $factor);
        $urgent = min($required, $urgentForecast * $factor);
        $averageSen = $this->landedCost->averageSen($supplier);

        return new SupplierBuffer(
            balance: $balance,
            floor: $floor,
            forecast: $forecast,
            marginPct: ($factor - 1) * 100,
            required: $required,
            urgent: $urgent,
            coverHours: $coverHours,
            urgentHours: $urgentHours,
            coversUntil: CarbonImmutable::now('UTC')->addHours($coverHours),
            busiestFrom: $from,
            busiestTo: $from?->addHours($coverHours),
            balanceMyr: $averageSen === null ? null : round($balance * $averageSen / 100, 2),
            requiredMyr: $averageSen === null ? null : round($required * $averageSen / 100, 2),
            urgentMyr: $averageSen === null ? null : round($urgent * $averageSen / 100, 2),
        );
    }

    /**
     * @param  list<float>  $hourly  oldest first, the current hour last
     * @return array{float, ?CarbonImmutable} the busiest sum and its first hour with spend (earliest window on a tie)
     */
    private function busiest(array $hourly, int $hours, CarbonImmutable $firstHour): array
    {
        $sum = array_sum(array_slice($hourly, 0, $hours));
        $best = $sum;
        $bestStart = 0;
        for ($start = 1; $start + $hours <= count($hourly); $start++) {
            $sum += $hourly[$start + $hours - 1] - $hourly[$start - 1];
            if ($sum > $best + 0.000001) {
                $best = $sum;
                $bestStart = $start;
            }
        }

        if ($best <= 0) {
            return [0.0, null];
        }
        // Shown as "the 24 hours from …": start at the window's first hour with spend, not its quiet lead-in.
        while ($hourly[$bestStart] <= 0 && $bestStart < count($hourly) - 1) {
            $bestStart++;
        }

        return [$best, $firstHour->addHours($bestStart)];
    }

    /**
     * Spend (drawdowns not refunded) per clock hour for the last HISTORY_HOURS, zero-filled. Past hours
     * no longer change, so they are cached until the hour turns; only the current
     * hour is read on every call. A row committed just after the hour turned but
     * stamped before it, or a refund of a past hour's drawdown, shows from the
     * next hour's cache (the late refund errs on the safe side).
     *
     * @return list<float>
     */
    private function hourlySpend(Supplier $supplier, CarbonImmutable $hour): array
    {
        $first = $hour->subHours(self::HISTORY_HOURS - 1);
        $past = Cache::remember(
            "supplier-buffer:{$supplier->id}:{$hour->format('Y-m-d-H')}",
            3600,
            fn () => $this->spendByHour($supplier, $first, $hour),
        );
        $current = $this->spendByHour($supplier, $hour, $hour->addHour());

        return array_map(
            fn (int $i) => (float) ($i === self::HISTORY_HOURS - 1 ? ($current[$hour->format('Y-m-d H')] ?? 0) : ($past[$first->addHours($i)->format('Y-m-d H')] ?? 0)),
            range(0, self::HISTORY_HOURS - 1),
        );
    }

    /** @return array<string, float> spend keyed by UTC hour ("Y-m-d H"), from inclusive, to exclusive */
    private function spendByHour(Supplier $supplier, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $bucket = match (DB::connection()->getDriverName()) {
            'sqlite' => "strftime('%Y-%m-%d %H', d.created_at)",
            default => "DATE_FORMAT(d.created_at, '%Y-%m-%d %H')",
        };

        // A refund gives back every drawdown under its reference (SupplierFundingService::recordOrderRefund()),
        // so a refunded drawdown is left out in its own hour rather than netted in the refund's hour.
        return SupplierLedgerEntry::query()
            ->from('supplier_ledger_entries as d')
            ->where('d.supplier_id', $supplier->id)
            ->where('d.type', SupplierLedgerEntryType::OrderDrawdown->value)
            ->where('d.created_at', '>=', $from)
            ->where('d.created_at', '<', $to)
            ->whereNotExists(fn ($q) => $q->from('supplier_ledger_entries as r')
                ->where('r.type', SupplierLedgerEntryType::Refund->value)
                ->whereColumn('r.supplier_id', 'd.supplier_id')
                ->whereColumn('r.reference_type', 'd.reference_type')
                ->whereColumn('r.reference_id', 'd.reference_id')
                ->whereColumn('r.supplier_reference', 'd.supplier_reference'))
            ->selectRaw("{$bucket} as spend_hour, SUM(-d.amount) as spent")
            ->groupByRaw($bucket)
            ->pluck('spent', 'spend_hour')
            ->map(fn ($v) => (float) $v)
            ->all();
    }

    /** The lower of what the supplier last told us and what the ledger has drawn since. */
    private function balance(Supplier $supplier): ?float
    {
        $polled = $supplier->balance === null ? null : (float) $supplier->balance;
        $ledgerInUse = $supplier->ledgerEntries()->where('type', SupplierLedgerEntryType::Topup->value)->exists();

        if (! $ledgerInUse) {
            return $polled;
        }

        $ledger = (float) $supplier->supplierLedgerBalance();

        return $polled === null ? $ledger : min($polled, $ledger);
    }

    /** A whole number of hours from 1 to $max; blank or out of range is the default (capped at $max). */
    private function hours(Supplier $supplier, string $key, int $default, int $max): int
    {
        $value = $this->number($supplier, $key);

        return $value !== null && $value >= 1 ? min($max, (int) $value) : min($max, $default);
    }

    private function number(Supplier $supplier, string $key): ?float
    {
        $value = $supplier->api_config[$key] ?? null;

        return is_numeric($value) ? (float) $value : null;
    }
}
