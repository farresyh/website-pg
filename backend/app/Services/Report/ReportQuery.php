<?php

namespace App\Services\Report;

use App\Models\LedgerEntry;
use App\Models\Order;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Order\PaymentStatus;
use App\Support\MalaysiaTime;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The queries every Reports figure is built from: which orders count as
 * sales, and which ledger rows are profit. The definitions are in
 * `ReportService`; nothing outside this folder calls this.
 *
 * ADR-086 PR-1 (2026-09-11): every breakdown aggregates in SQL
 * (`GROUP BY`), not PHP `->get()`+`foreach` — a null-year (all-time)
 * filter used to pull every paid order in history into memory on each
 * Reports-tab load. The #1 correctness risk in doing this is that every
 * delivered order carries **two** `order_profit` ledger rows (a
 * platform-split and an affiliate-split) — a single query that JOINs
 * `orders` to `ledger_entries` and also sums `final_amount` in that same
 * row set double-counts sales, since the order row is matched once per
 * ledger row. The fix, applied consistently: sales/count are always
 * aggregated from `orders` alone (`salesByGroup()`), profit is always
 * aggregated from `ledger_entries` JOINed to `orders` but *only* summing
 * `ledger_entries.amount`, grouped by `(key, owner_type)`
 * (`profitByGroup()`) — the two never share a row set, then get merged
 * by group key in PHP. `tests/Feature/Services/Report/ReportServiceTest.php`'s
 * `*_sales_not_doubled_by_dual_ledger_rows` tests lock this in per
 * dimension.
 */
final class ReportQuery
{
    public function scopedOrders(?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope): Builder
    {
        $query = Order::query()
            ->where('is_test', false)
            ->where('payment_status', PaymentStatus::Paid->value)
            // Defensive floor, not just the year/month filter below: a
            // Paid order should always carry paid_at (see the
            // 2026-08-26 backfill migration for why this was ever
            // false on real data) — never let a null slip through as
            // an unscoped/epoch-dated row.
            ->whereNotNull('paid_at');

        if ($from !== null) {
            $query->where('paid_at', '>=', $from);
        }

        if ($toExclusive !== null) {
            $query->where('paid_at', '<', $toExclusive);
        }

        return $scope->applyToOrders($query);
    }

    /** The ledger's `order_profit` rows in the range, joined to their orders. The one filter behind both profit figures. */
    private function profitRows(?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope): Builder
    {
        $query = LedgerEntry::query()
            ->join('orders', function ($join) {
                $join->on('orders.id', '=', 'ledger_entries.reference_id')
                    ->where('ledger_entries.reference_type', '=', 'order');
            })
            ->where('ledger_entries.type', 'order_profit')
            ->where('orders.is_test', false)
            // ADR-127 P1: profit is filed by when it was earned (recognition,
            // or a correction's own date); sales stay on `paid_at`.
            ->whereRaw(LedgerEntry::orderProfitDateSql().' IS NOT NULL');

        if ($from !== null) {
            $query->whereRaw(LedgerEntry::orderProfitDateSql().' >= ?', [$from]);
        }

        if ($toExclusive !== null) {
            $query->whereRaw(LedgerEntry::orderProfitDateSql().' < ?', [$toExclusive]);
        }

        return $scope->applyToOrders($query);
    }

    public function profitTotals(?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope): array
    {
        $totals = $this->profitRows($from, $toExclusive, $scope)->selectRaw('ledger_entries.owner_type as owner_type, SUM(ledger_entries.amount) as total')
            ->groupBy('ledger_entries.owner_type')
            ->pluck('total', 'owner_type');

        return [
            'platform' => (int) ($totals['platform'] ?? 0),
            'affiliate' => (int) ($totals['affiliate'] ?? 0),
        ];
    }

    /**
     * Generic sales+count rollup grouped by an arbitrary SQL expression
     * (a day bucket, `game_id`, `payment_method`, `affiliate_id`, ...),
     * shared by every breakdown. `$groupExpr` is a fixed,
     * hardcoded-per-callsite SQL fragment — never user input.
     */
    public function salesByGroup(Builder $ordersQuery, string $groupExpr): Collection
    {
        return $ordersQuery
            ->selectRaw("{$groupExpr} as report_key, COALESCE(SUM(".Order::netSalesSql().'), 0) as sales, COUNT(*) as orders_count')
            ->groupBy('report_key')
            ->get()
            ->keyBy('report_key');
    }

    /**
     * Generic profit rollup grouped by an arbitrary SQL expression over
     * the JOINed `orders` table (a day bucket, `orders.game_id`,
     * `orders.affiliate_id`, ...) — the counterpart to `salesByGroup()`.
     *
     * Deliberately never selects/sums `orders.final_amount` in this
     * joined row set — see this class's own doc comment for why (every
     * delivered order has two `order_profit` ledger rows, so summing
     * `final_amount` here would double it). Only `ledger_entries.amount`
     * is summed, grouped by `(key, owner_type)`, which is exactly what
     * the old row-by-row PHP accumulation did — just pushed into SQL.
     * `$groupExpr` is a fixed, hardcoded-per-callsite SQL fragment —
     * never user input.
     *
     * @return Collection<string, array{platform: int, affiliate: int}>
     */
    public function profitByGroup(?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope, string $groupExpr, bool $storefrontOnly = false): Collection
    {
        $query = $this->profitRows($from, $toExclusive, $scope);

        if ($storefrontOnly) {
            $query->whereNull('orders.wallet_reseller_id');
        }

        return $query
            ->selectRaw("{$groupExpr} as report_key, ledger_entries.owner_type as owner_type, SUM(ledger_entries.amount) as total")
            ->groupBy('report_key', 'ledger_entries.owner_type')
            ->get()
            ->groupBy('report_key')
            ->map(fn (Collection $rows) => [
                'platform' => (int) ($rows->firstWhere('owner_type', LedgerOwnerType::Platform->value)->total ?? 0),
                'affiliate' => (int) ($rows->firstWhere('owner_type', LedgerOwnerType::Affiliate->value)->total ?? 0),
            ]);
    }

    /** "All time" as a bounded range, for the month-level lines that need one. */
    public static function boundedRange(?CarbonImmutable $from, ?CarbonImmutable $toExclusive): array
    {
        return [$from ?? CarbonImmutable::create(2000, 1, 1, 0, 0, 0, 'UTC'), $toExclusive ?? CarbonImmutable::now()->addSecond()->startOfSecond()];
    }

    /**
     * Asia/Kuala_Lumpur (fixed UTC+8, no DST) day-bucket SQL expression
     * for a UTC `datetime` column. Driver-conditional because the fast
     * test suite runs sqlite (`phpunit.xml`) while production is MySQL —
     * `CONVERT_TZ()` doesn't exist in sqlite, and sqlite's date functions
     * don't exist in MySQL. `$column` is a fixed, hardcoded-per-callsite
     * identifier — never user input.
     */
    public function dayBucketExpr(string $column): string
    {
        return MalaysiaTime::dateSql($column);
    }

    /** The KL hour (0-23) of a UTC timestamp column, driver-conditional like the day. */
    public function hourBucketExpr(string $column): string
    {
        return match (DB::connection()->getDriverName()) {
            'sqlite' => "CAST(strftime('%H', {$column}, '+8 hours') AS INTEGER)",
            default => "HOUR(CONVERT_TZ({$column}, '+00:00', '+08:00'))",
        };
    }
}
