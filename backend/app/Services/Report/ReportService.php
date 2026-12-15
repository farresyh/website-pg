<?php

namespace App\Services\Report;

use App\Models\Affiliate;
use App\Models\BudgetEnvelopePosting;
use App\Models\Campaign;
use App\Models\Game;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\PlatformSettings;
use App\Models\PromoCodeClick;
use App\Models\PromoCodeRedemption;
use App\Models\Reseller;
use App\Models\SettledTransaction;
use App\Models\Voucher;
use App\Services\Accounting\EnvelopePostingType;
use App\Services\Accounting\MonthlyAccountingSummaryService;
use App\Services\Accounting\RecognisedRevenue;
use App\Services\Accounting\SettlementMatchType;
use App\Services\Campaign\CampaignFeeSchedule;
use App\Services\Campaign\PromoCustomer;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\PaymentStatus;
use App\Services\Pricing\PricingBasis;
use App\Services\Rebate\RebateLiability;
use App\Support\MalaysiaTime;
use App\Support\PeriodComparison;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * RPT-1..3 (docs/prd.md §6.9). Every figure here is grilled and pinned
 * (2026-08-26 session) against two hard rules:
 *
 * - "Sales"/"orders count"/"latest order" only ever count
 *   payment_status=Paid orders, scoped by `paid_at` (when money actually
 *   arrived), never `created_at` (when checkout merely started) — an
 *   abandoned/still-pending checkout has no business value yet.
 * - "Profit" is never read off Order.platform_profit/affiliate_profit
 *   directly (those columns are stamped at checkout time, before the
 *   delivery outcome is known). It is summed from `ledger_entries`
 *   type=order_profit instead, which OrderFulfillmentService only ever
 *   credits on a *successful delivery* — mirrors WTH-4's own "ledger,
 *   not a cached field" rule. An order that got paid but never
 *   delivered (and became a store-credit Voucher instead, ADR-004)
 *   correctly contributes $0 profit here, forever, unless it later
 *   delivers.
 *
 * All money figures are integer sen. All day-bucketing uses
 * Asia/Kuala_Lumpur (the business's own timezone), not server/UTC.
 *
 * ADR-086 PR-1 (2026-09-11): every breakdown below aggregates in SQL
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
final class ReportService
{
    /**
     * ADR-127 decision 9 — walks Reports' owner profit (market rate, from
     * the ledger) to the Monthly Summary's operating profit (accounts):
     *
     *   owner_profit
     *   + membership_revenue + payment_processing_gain_loss + foreign_exchange_gain_loss − bank_transfer_fees
     *   + affiliate_tier_fees + voucher_breakage (marketing vouchers sit on
     *   their envelope instead, ADR-153)
     *   + supplier_manual_adjustments
     *   − cogs_funding_difference (funded cost above the order's own cost)
     *   + ledger_vs_order_figures (the accounts' order margin — revenue less
     *     each order's cost and the affiliate commission — less owner profit;
     *     0 unless the ledger and the orders' own figures disagree. Was the
     *     sum of manual corrections, which double-counted a correction that
     *     brought the ledger back to the order: 10 sen on order 15, 2026-11-01)
     *   = operating_profit + unexplained_difference
     *
     * `unexplained_difference` must be 0 and is always returned. An open
     * bound becomes the beginning of time or now. Company-wide only.
     */
    public function profitBridge(?CarbonImmutable $from, ?CarbonImmutable $toExclusive): array
    {
        [$from, $toExclusive] = self::boundedRange($from, $toExclusive);
        $lines = app(MonthlyAccountingSummaryService::class)->profitLines(Carbon::instance($from), Carbon::instance($toExclusive));
        $ownerProfit = $this->profitTotals($from, $toExclusive, ReportScope::all())['platform'];

        $rows = [
            'owner_profit' => $ownerProfit,
            'membership_revenue' => $lines['membership_revenue_sen'],
            'payment_processing_gain_loss' => $lines['payment_processing_gain_loss_sen'],
            'foreign_exchange_gain_loss' => $lines['foreign_exchange_gain_loss_sen'],
            'bank_transfer_fees' => -$lines['bank_transfer_fees_sen'],
            'affiliate_tier_fees' => $lines['affiliate_tier_fees_sen'],
            'voucher_breakage' => $lines['voucher_breakage_sen'],
            'supplier_manual_adjustments' => $lines['supplier_manual_adjustments_sen'],
            'reseller_rebates' => -$lines['reseller_rebates_sen'],
            'reseller_rebate_breakage' => $lines['reseller_rebate_breakage_sen'],
            'cogs_funding_difference' => -$lines['cogs_funding_difference_sen'],
            'ledger_vs_order_figures' => $lines['sales_revenue_sen'] - $lines['cogs_at_order_cost_sen'] - $lines['affiliate_commission_expense_sen'] - $ownerProfit,
        ];

        return [
            ...$rows,
            'operating_profit' => $lines['operating_profit_sen'],
            'unexplained_difference' => array_sum($rows) - $lines['operating_profit_sen'],
        ];
    }

    /**
     * ADR-086 filter-unification follow-up (2026-09-11) — replaces the
     * Reports page's old separate Year/Month picker with one date-range
     * filter that every tab, including the trend chart, resolves the
     * same way. `$fromDate`/`$toDate` are KL calendar dates
     * ('YYYY-MM-DD'), inclusive on both ends from the caller's point of
     * view — `$toDate` is converted to an exclusive UTC instant (KL
     * midnight of the *next* day) so callers keep comparing with `<`,
     * never `<=`. Either or both null means "no bound" on that side —
     * both null is the "All time" filter.
     */
    public function dateRangeFromDates(?string $fromDate, ?string $toDate): array
    {
        $from = $fromDate !== null ? self::klDay($fromDate, 'from')->setTimezone('UTC') : null;
        $toExclusive = $toDate !== null ? self::klDay($toDate, 'to')->addDay()->setTimezone('UTC') : null;

        return [$from, $toExclusive];
    }

    /**
     * A KL calendar day from a strict `Y-m-d`, inside 2020–2100. A year typed
     * half-way (`0002-10-01`) once made the trend zero-fill a row per day
     * since year 2 and ran production out of memory (2026-11-09); every admin
     * date filter routes through here, so it is refused once, as a 422.
     */
    private static function klDay(string $date, string $field): CarbonImmutable
    {
        $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1
            ? CarbonImmutable::createFromFormat('!Y-m-d', $date, MalaysiaTime::TIMEZONE)
            : null;

        if (! $day instanceof CarbonImmutable || $day->format('Y-m-d') !== $date || $day->year < 2020 || $day->year > 2100) {
            throw ValidationException::withMessages([$field => ['Pick a date between 2020-01-01 and 2100-12-31.']]);
        }

        return $day;
    }

    /**
     * ADR-104 2026-10-08 addendum R17 — the trend chart's range. Same as
     * every other tab when bounded; an unbounded side becomes the first
     * paid order's KL day (in this filter's scope) or today, so "All
     * time" really is all time. The page picks the bucket from the length.
     * ponytail: zero-fills one row per day (~1,100 after 3 years); bucket
     * server-side if that ever gets slow.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function trendRange(?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope): array
    {
        $todayKl = CarbonImmutable::now(MalaysiaTime::TIMEZONE)->startOfDay();

        if ($from === null) {
            $firstPaidAt = $this->scopedOrders(null, $toExclusive, $scope)->min('paid_at');
            $from = ($firstPaidAt !== null
                ? CarbonImmutable::parse($firstPaidAt, 'UTC')->setTimezone(MalaysiaTime::TIMEZONE)->startOfDay()
                : $todayKl)->setTimezone('UTC');
        }

        return [$from, $toExclusive ?? $todayKl->addDay()->setTimezone('UTC')];
    }

    /** "All time" as a bounded range, for the month-level lines that need one. */
    private static function boundedRange(?CarbonImmutable $from, ?CarbonImmutable $toExclusive): array
    {
        return [$from ?? CarbonImmutable::create(2000, 1, 1, 0, 0, 0, 'UTC'), $toExclusive ?? CarbonImmutable::now()->addSecond()->startOfSecond()];
    }

    /**
     * ADR-154 decision 28 (PR 6): the FX difference beside Reports' profit,
     * which is booked at the order's own quote and so never holds it. The
     * books' FX line, narrowed by the region's charge currency: each settled
     * row in the range of its `settled_on`, orders and memberships alike, so
     * all regions add up to `foreign_exchange_gain_loss_sen`. A Malaysian
     * charge has none. `unsettled_orders`: foreign orders paid in the range
     * no settled row matches yet, whose difference is still unknown. Null
     * under an affiliate filter: settled rows carry no brand.
     *
     * @return array{settled_fx_sen: int, unsettled_orders: int}|null
     */
    public function foreignExchange(?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope): ?array
    {
        if ($scope->affiliateId !== null) {
            return null;
        }
        [$from, $toExclusive] = self::boundedRange($from, $toExclusive);

        $settledFx = SettledTransaction::query()
            ->settledIn($from, $toExclusive)
            ->when($scope->region !== null, fn (Builder $q) => $q->where('charge_currency', $scope->region->currency()))
            ->sum(DB::raw(SettledTransaction::FX_DIFFERENCE_SQL));

        $unsettled = $this->scopedOrders($from, $toExclusive, $scope)
            ->where('currency', '<>', 'MYR')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('chip_settled_transactions')
                ->where('matched_type', SettlementMatchType::Order->value)
                ->whereColumn('matched_id', 'orders.id'))
            ->count();

        return ['settled_fx_sen' => (int) $settledFx, 'unsettled_orders' => $unsettled];
    }

    /**
     * ADR-139 decision 24: the reseller rebate earned in the range, less
     * rewards that lapsed in it (the Monthly Summary's `reseller_rebates_sen`).
     * A month counts where its 1st falls. Per-order profit is unchanged; this
     * is a separate line. Null under any filter: it is a company line (resellers
     * have no brand, and the books have no region).
     */
    public function resellerRebates(?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope): ?int
    {
        if (! $scope->isCompanyWide()) {
            return null;
        }
        [$from, $toExclusive] = self::boundedRange($from, $toExclusive);

        return app(RebateLiability::class)->reductionSen($from, $toExclusive);
    }

    public function summary(?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope): array
    {
        // One pass for the two aggregates (was a separate ->sum() and
        // ->count()); the latest-order row can't fold into a GROUP-less
        // aggregate, so it stays its own query — two, down from three.
        $totals = $this->scopedOrders($from, $toExclusive, $scope)
            ->selectRaw('COALESCE(SUM('.Order::netSalesSql().'), 0) as total_sales, COUNT(*) as orders_count, COALESCE(SUM(CASE WHEN cost_rate = ? THEN 1 ELSE 0 END), 0) as market_rate_orders', [Order::COST_RATE_MARKET])
            ->first();
        $totalSales = (int) $totals->total_sales;
        $ordersCount = (int) $totals->orders_count;

        $latest = $this->scopedOrders($from, $toExclusive, $scope)
            ->orderByDesc('paid_at')
            ->first(['id', 'order_number', 'paid_at', 'customer_email', 'final_amount']);

        $profit = $this->profitTotals($from, $toExclusive, $scope);

        return [
            'total_sales' => $totalSales,
            'orders_count' => $ordersCount,
            'platform_profit' => $profit['platform'],
            'affiliate_profit' => $profit['affiliate'],
            'margin_pct' => $totalSales > 0 ? round($profit['platform'] / $totalSales * 100, 2) : 0.0,
            'reseller_rebates' => $this->resellerRebates($from, $toExclusive, $scope),
            // ADR-134 decision 13: orders whose profit rests on the market mid-rate, not the deposit's landed cost; the page says so when any are in range.
            'market_rate_orders' => (int) $totals->market_rate_orders,
            'avg_order_value' => $ordersCount > 0 ? (int) round($totalSales / $ordersCount) : 0,
            'latest_order' => $latest ? [
                'id' => $latest->id,
                'order_number' => $latest->order_number,
                'paid_at' => $latest->paid_at?->setTimezone(MalaysiaTime::TIMEZONE)->toIso8601String(),
                'customer_email' => $latest->customer_email,
                'final_amount' => $latest->final_amount,
            ] : null,
        ];
    }

    /**
     * ADR-104 2026-10-08 addendum R12–R14 — the summary's Compare block:
     * the same `summary()` over the previous range, and each KPI's change
     * through the shared `PeriodComparison`. No new aggregation. Null for
     * an unbounded ("All time") range, which has no previous period.
     */
    public function summaryComparison(array $current, ?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope, bool $monthToDate): ?array
    {
        return $this->compareWith($from, $toExclusive, $monthToDate,
            fn ($prevFrom, $prevTo) => Arr::except($this->summary($prevFrom, $prevTo, $scope), 'latest_order'),
            function (array $previous) use ($current) {
                $changes = $this->changes($current, $previous, ['total_sales', 'orders_count', 'platform_profit', 'affiliate_profit', 'avg_order_value']);
                $changes['margin_pct'] = PeriodComparison::points($current['margin_pct'], $previous['margin_pct'], $previous['total_sales'] > 0);

                return $changes;
            },
        );
    }

    /**
     * R13 Phase 1 — Compare for the Membership tab's KPI cards: the same
     * breakdown over the previous range, through the same seam as the summary.
     */
    public function membershipComparison(array $current, ?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope, bool $monthToDate): ?array
    {
        return $this->compareWith($from, $toExclusive, $monthToDate,
            fn ($prevFrom, $prevTo) => $this->membershipBreakdown($prevFrom, $prevTo, $scope),
            fn (array $previous) => $this->changes($current, $previous, array_keys($current)),
        );
    }

    /** R13 Phase 1 — Compare for the Partners tab's channel cards: each channel's sales. */
    public function channelComparison(array $current, ?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope, bool $monthToDate): ?array
    {
        $salesByChannel = fn (array $breakdown) => array_column($breakdown['channels'], 'sales', 'channel');

        return $this->compareWith($from, $toExclusive, $monthToDate,
            fn ($prevFrom, $prevTo) => $this->channelBreakdown($prevFrom, $prevTo, $scope),
            fn (array $previous) => $this->changes($salesByChannel($current), $salesByChannel($previous), array_keys($salesByChannel($current))),
        );
    }

    /**
     * ADR-104 2026-10-15 — Compare for the Dashboard's Top games: each
     * listed game's sales against the same game's previous-range sales
     * (zero when it sold nothing then, so "new"). Keyed by game_id.
     */
    public function gameComparison(array $games, ?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope, bool $monthToDate): ?array
    {
        $current = array_column($games, 'sales', 'game_id');

        return $this->compareWith($from, $toExclusive, $monthToDate,
            fn ($prevFrom, $prevTo) => array_intersect_key(array_column($this->gameBreakdown($prevFrom, $prevTo, $scope), 'sales', 'game_id'), $current),
            fn (array $previous) => $this->changes($current, $previous + array_fill_keys(array_keys($current), 0), array_keys($current)),
        );
    }

    /**
     * The one Compare seam (R12–R14): `$fetch` re-runs the tab's own
     * breakdown over the previous range, `$changes` turns current vs
     * previous into `PeriodComparison` results. Null for an unbounded
     * ("All time") range, which has no previous period.
     *
     * @param  \Closure(CarbonImmutable, CarbonImmutable): array  $fetch
     * @param  \Closure(array): array  $changes
     */
    private function compareWith(?CarbonImmutable $from, ?CarbonImmutable $toExclusive, bool $monthToDate, \Closure $fetch, \Closure $changes): ?array
    {
        if ($from === null || $toExclusive === null) {
            return null;
        }

        [$prevFrom, $prevTo] = PeriodComparison::previousRange($from, $toExclusive, $monthToDate);
        $previous = $fetch($prevFrom, $prevTo);

        return [
            'previous_range' => PeriodComparison::rangeLabel($prevFrom, $prevTo),
            'previous' => $previous,
            'changes' => $changes($previous),
        ];
    }

    private function changes(array $current, array $previous, array $keys): array
    {
        return array_combine($keys, array_map(fn ($key) => PeriodComparison::change($current[$key], $previous[$key]), $keys));
    }

    /**
     * ADR-104 2026-10-08 addendum R7 — walks Paid sales (money collected)
     * to recognised revenue (the Monthly Summary's figure, from the one
     * `RecognisedRevenue` seam). Per order, `final_amount = selling_price
     * − voucher_discount + transaction_fee`, so:
     *
     *   paid_sales − transaction_fees + voucher_discounts
     *   − not_recognised (paid in the range, not recognised in it: failed, in flight,
     *     an unsettled partial, or delivered in a later range; selling_price net of wallet refunds)
     *   + recognised_from_other_periods (recognised in the range, paid in another one; ADR-127)
     *   − partial_compensation (settled partials: compensation not already out of Paid sales as a wallet refund)
     *   = recognised_revenue + unexplained_difference
     *
     * `unexplained_difference` must be 0; it is returned, never hidden,
     * so a future drift between the two definitions shows on the page. An
     * order recognised but never paid stays unexplained on purpose.
     * Company-wide only: the Monthly Summary has no affiliate dimension.
     */
    public function accountingBridge(?CarbonImmutable $from, ?CarbonImmutable $toExclusive): array
    {
        $revenue = app(RecognisedRevenue::class);
        $recognisedIds = $revenue->recognisedOrders($from, $toExclusive)->pluck('id')->all();
        $settledPartials = $revenue->settledPartialOrders($from, $toExclusive)
            ->filter(fn (Order $o) => $o->payment_status === PaymentStatus::Paid);

        // selling_price net of wallet refunds, from the shared Net Sales seam.
        $netSelling = 'selling_price - '.Order::walletRefundSql();

        $totals = $this->scopedOrders($from, $toExclusive, ReportScope::all())
            ->selectRaw('COALESCE(SUM('.Order::netSalesSql().'), 0) as paid_sales, COALESCE(SUM(transaction_fee), 0) as fees, COALESCE(SUM(voucher_discount), 0) as discounts')
            ->first();

        $notRecognised = (int) $this->scopedOrders($from, $toExclusive, ReportScope::all())
            ->whereNotIn('id', $recognisedIds)
            ->sum(DB::raw($netSelling));

        $paidInRange = $this->scopedOrders($from, $toExclusive, ReportScope::all())->pluck('id')->all();
        $fromOtherPeriods = (int) $this->scopedOrders(null, null, ReportScope::all())
            ->whereIn('id', $recognisedIds)
            ->whereNotIn('id', $paidInRange)
            ->sum(DB::raw($netSelling));

        $settledNetSelling = (int) Order::query()
            ->whereIn('id', $settledPartials->pluck('id'))
            ->sum(DB::raw($netSelling));
        $partialCompensation = $settledNetSelling - (int) $settledPartials->sum(fn (Order $o) => $revenue->keptSen($o));

        $recognised = $revenue->revenueSen($from, $toExclusive);
        $walked = (int) $totals->paid_sales - (int) $totals->fees + (int) $totals->discounts - $notRecognised + $fromOtherPeriods - $partialCompensation;

        return [
            'paid_sales' => (int) $totals->paid_sales,
            'transaction_fees' => (int) $totals->fees,
            'voucher_discounts' => (int) $totals->discounts,
            'not_recognised' => $notRecognised,
            'recognised_from_other_periods' => $fromOtherPeriods,
            'partial_compensation' => $partialCompensation,
            'recognised_revenue' => $recognised,
            'unexplained_difference' => $walked - $recognised,
        ];
    }

    /**
     * ADR-086 filter-unification follow-up (2026-09-11) — the trend chart
     * now follows the SAME date-range filter as every other tab, instead
     * of its own private "last N days from today" toggle (RPT-2's
     * original 2026-08-26 rule, reversed after the founder found the two
     * filters silently disagreeing in production). `$from`/`$toExclusive`
     * are always concrete (never null) — `trendRange()` resolves "All
     * time" to the first paid order through today (ADR-104 R17), so this
     * method never has to guess a range to zero-fill.
     *
     * Sales are attributed to the order's `paid_at` day (KL) and profit
     * to its `recognised_at` day (ADR-127 P1; it was `paid_at`, accepted
     * in 2026-08 while delivery was near-instant, until joki and manual
     * orders made a past day's profit move when they were delivered).
     */
    public function dailyTrend(CarbonImmutable $from, CarbonImmutable $toExclusive, ReportScope $scope): array
    {
        $salesByDate = $this->salesByGroup($this->scopedOrders($from, $toExclusive, $scope), $this->dayBucketExpr('paid_at'));
        $profitByDate = $this->profitByGroup($from, $toExclusive, $scope, $this->dayBucketExpr(LedgerEntry::orderProfitDateSql()));

        $startKl = $from->setTimezone(MalaysiaTime::TIMEZONE)->startOfDay();
        $endKlExclusive = $toExclusive->setTimezone(MalaysiaTime::TIMEZONE)->startOfDay();

        $rows = [];
        $cursor = $startKl;

        while ($cursor->lt($endKlExclusive)) {
            $key = $cursor->toDateString();
            $profit = $profitByDate->get($key);
            $rows[] = [
                'date' => $key,
                'sales' => (int) ($salesByDate->get($key)->sales ?? 0),
                'orders_count' => (int) ($salesByDate->get($key)->orders_count ?? 0),
                'platform_profit' => $profit['platform'] ?? 0,
                'affiliate_profit' => $profit['affiliate'] ?? 0,
            ];
            $cursor = $cursor->addDay();
        }

        return $rows;
    }

    /**
     * ADR-104 2026-10-15 — Dashboard Busy hours: paid orders per KL hour of
     * `paid_at`, summed over the range. Same population as every Sales
     * figure (`scopedOrders()`), one row per hour, zero-filled.
     *
     * @return list<array{hour: int, orders_count: int}>
     */
    public function busyHours(?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope): array
    {
        $counts = $this->scopedOrders($from, $toExclusive, $scope)
            ->selectRaw($this->hourBucketExpr('paid_at').' as report_hour, COUNT(*) as orders_count')
            ->groupBy('report_hour')
            ->pluck('orders_count', 'report_hour');

        return array_map(fn (int $hour) => ['hour' => $hour, 'orders_count' => (int) ($counts[$hour] ?? 0)], range(0, 23));
    }

    /**
     * ADR-104 2026-10-15 — Dashboard Highlights, each null when it has no
     * data. `best_day` is also null for a one-day range, where it means
     * nothing. Money is net sales (`Order::netSalesSql()`), as in Sales.
     */
    public function highlights(?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope): array
    {
        $oneDay = $from !== null && $toExclusive !== null && (int) $from->diffInDays($toExclusive) <= 1;
        $bestDay = $oneDay ? null : $this->bestDay($from, $toExclusive, $scope);

        if ($bestDay !== null) {
            $bestDay['is_all_time_record'] = $this->bestDay(null, null, $scope)['date'] === $bestDay['date'];
        }

        $topReseller = $this->resellerBreakdown($from, $toExclusive, $scope)[0] ?? null;

        $biggest = $this->scopedOrders($from, $toExclusive, $scope)
            ->with(['game:id,name', 'package:id,name'])
            ->selectRaw('orders.*, '.Order::netSalesSql().' as net_amount')
            ->orderByDesc('net_amount')
            ->orderBy('id')
            ->first();

        return [
            'best_day' => $bestDay,
            'top_reseller' => $topReseller === null ? null : Arr::only($topReseller, ['reseller_id', 'reseller_name', 'sales', 'orders_count']),
            'biggest_order' => $biggest === null ? null : [
                'id' => $biggest->id,
                'order_number' => $biggest->order_number,
                'amount' => (int) $biggest->net_amount,
                'game_name' => $biggest->game?->name,
                'package_name' => $biggest->package?->name,
            ],
        ];
    }

    /**
     * The KL day with the most net sales; ties go to the earlier day, so a
     * later day only becomes the all-time record by beating it.
     * ponytail: the all-time call groups every paid order by day on each
     * load; cache it per day if that ever gets slow.
     *
     * @return array{date: string, sales: int, orders_count: int}|null
     */
    private function bestDay(?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope): ?array
    {
        $row = $this->scopedOrders($from, $toExclusive, $scope)
            ->selectRaw($this->dayBucketExpr('paid_at').' as report_key, SUM('.Order::netSalesSql().') as sales, COUNT(*) as orders_count')
            ->groupBy('report_key')
            ->orderByDesc('sales')
            ->orderBy('report_key')
            ->first();

        return $row === null ? null : ['date' => (string) $row->report_key, 'sales' => (int) $row->sales, 'orders_count' => (int) $row->orders_count];
    }

    /**
     * Overview tab's Detailed Data Table. Only emits days that actually
     * had a paid order — unlike dailyTrend(), which zero-fills every day
     * in range (needed for a continuous chart line); doing that here too
     * for an unbounded/all-time range would be an unbounded row count.
     * Newest first, matching the reference layout.
     */
    public function dailyBreakdown(?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope): array
    {
        $dayExpr = $this->dayBucketExpr('paid_at');

        $sales = $this->scopedOrders($from, $toExclusive, $scope)
            ->selectRaw("{$dayExpr} as report_key, COALESCE(SUM(".Order::netSalesSql().'), 0) as sales, COUNT(*) as orders_count, COALESCE(SUM(transaction_fee), 0) as transaction_fees')
            ->groupBy('report_key')
            ->get()
            ->keyBy('report_key');

        $profitByDate = $this->profitByGroup($from, $toExclusive, $scope, $this->dayBucketExpr(LedgerEntry::orderProfitDateSql()));

        $rows = [];

        foreach ($sales as $date => $row) {
            $ordersCount = (int) $row->orders_count;
            $profit = $profitByDate->get($date);

            $rows[] = [
                'date' => $date,
                'orders_count' => $ordersCount,
                'sales' => (int) $row->sales,
                'platform_profit' => $profit['platform'] ?? 0,
                'affiliate_profit' => $profit['affiliate'] ?? 0,
                'transaction_fees' => (int) $row->transaction_fees,
                'avg_order_value' => (int) round($row->sales / $ordersCount),
            ];
        }

        usort($rows, fn (array $a, array $b) => strcmp($b['date'], $a['date']));

        return $rows;
    }

    /**
     * Games tab (+ Overview's "Top Performing Games" when limit is
     * passed) — same per-order grouping pattern as dailyBreakdown, keyed
     * by game_id instead of date.
     */
    public function gameBreakdown(?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope, ?int $limit = null): array
    {
        $sales = $this->salesByGroup($this->scopedOrders($from, $toExclusive, $scope), 'COALESCE(game_id, 0)');
        $profitByGame = $this->profitByGroup($from, $toExclusive, $scope, 'COALESCE(orders.game_id, 0)');

        $gameIds = $sales->keys()->reject(fn ($id) => (int) $id === 0)->all();
        $games = Game::query()->whereIn('id', $gameIds)->get(['id', 'name', 'image_url'])->keyBy('id');
        $totalSales = (int) $sales->sum('sales');

        $rows = [];

        foreach ($sales as $gameId => $row) {
            $gameIdInt = (int) $gameId;
            $ordersCount = (int) $row->orders_count;
            $profit = $profitByGame->get($gameId);

            $rows[] = [
                'game_id' => $gameIdInt ?: null,
                'game_name' => $games[$gameIdInt]->name ?? 'Unknown Game',
                'image_url' => $games[$gameIdInt]->image_url ?? null,
                'sales' => (int) $row->sales,
                'orders_count' => $ordersCount,
                'platform_profit' => $profit['platform'] ?? 0,
                'affiliate_profit' => $profit['affiliate'] ?? 0,
                'avg_order_value' => (int) round($row->sales / $ordersCount),
                'pct_of_sales' => $totalSales > 0 ? round($row->sales / $totalSales * 100, 2) : 0.0,
            ];
        }

        usort($rows, fn (array $a, array $b) => $b['sales'] <=> $a['sales']);

        return $limit !== null ? array_slice($rows, 0, $limit) : $rows;
    }

    /**
     * ADR-104 2026-11-03 addendum (PRD §16 item 94): the Games tab's
     * best-selling products. Same scope and profit rollup as
     * gameBreakdown(), grouped by the product snapshotted on each order
     * (`orders.product_key`, Package::productKey()), so a resend swap or a
     * renamed, deleted or recreated package never moves a sale. The name is
     * the one on the product's latest order in the period.
     *
     * @return list<array<string, mixed>>
     */
    public function productBreakdown(?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope): array
    {
        $groupExpr = "COALESCE(orders.product_key, '')";
        $sales = $this->salesByGroup($this->scopedOrders($from, $toExclusive, $scope), $groupExpr);
        $profit = $this->profitByGroup($from, $toExclusive, $scope, $groupExpr);
        $names = $this->scopedOrders($from, $toExclusive, $scope)
            ->orderByDesc('orders.id')
            ->get(['orders.product_key', 'orders.product_name'])
            ->unique('product_key')
            ->pluck('product_name', 'product_key');

        $gameOf = fn (string $key) => (int) strtok($key, ':');
        $gameSales = $sales->groupBy(fn ($row, $key) => $gameOf((string) $key))->map(fn ($rows) => (int) $rows->sum('sales'));
        $games = Game::query()->whereIn('id', $gameSales->keys()->reject(fn ($id) => $id === 0))->pluck('name', 'id');

        $rows = [];

        foreach ($sales as $key => $row) {
            $key = (string) $key;
            $gameId = $gameOf($key);
            $gameTotal = $gameSales->get($gameId, 0);

            $rows[] = [
                'product_key' => $key,
                'game_id' => $gameId ?: null,
                'game_name' => $games[$gameId] ?? 'Unknown Game',
                'product_name' => $names[$key] ?? 'Unknown product',
                'sales' => (int) $row->sales,
                'orders_count' => (int) $row->orders_count,
                'platform_profit' => $profit->get($key)['platform'] ?? 0,
                'affiliate_profit' => $profit->get($key)['affiliate'] ?? 0,
                'pct_of_game_sales' => $gameTotal > 0 ? round($row->sales / $gameTotal * 100, 2) : 0.0,
            ];
        }

        usort($rows, fn (array $a, array $b) => $b['sales'] <=> $a['sales']);

        return $rows;
    }

    /**
     * Payment Methods tab — sales/order share only (mirrors the
     * reference's "Sales by Payment Channel" panel), no profit split:
     * the payment channel a customer picked has no bearing on profit
     * recognition, which is delivery-driven, not payment-driven.
     */
    public function paymentMethodBreakdown(?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope): array
    {
        // Split a category by the method that took the payment (GrabPay vs Touch 'n Go, not one "e-wallet"
        // row) only where the category has more than one method: a one-method category stays one row even
        // with an old channel code in it (prod's `duitnow_qr` beside `dnqr`). A voucher cover, a wallet
        // order or an old order stays on its category (PaymentMethod::paidThroughLabel()).
        $groups = $this->scopedOrders($from, $toExclusive, $scope)
            ->selectRaw("COALESCE(payment_method, 'unknown') as method, channel_code, COALESCE(SUM(".Order::netSalesSql().'), 0) as sales, COUNT(*) as orders_count')
            ->groupBy('method', 'channel_code')
            ->get();
        $index = PaymentMethod::channelIndex();
        $methodsPerCategory = array_count_values(array_column($index, 'category'));

        $rows = [];
        foreach ($groups as $group) {
            $label = ($methodsPerCategory[$group->method] ?? 0) > 1 ? PaymentMethod::paidThroughLabel($index, $group->channel_code, $group->method) : null;
            $key = $group->method.'|'.($label === null ? '' : $group->channel_code);
            $rows[$key] ??= ['payment_method' => $group->method, 'channel_code' => $label === null ? null : $group->channel_code, 'channel_label' => $label ?? PaymentMethod::orderMethodLabel($group->method), 'sales' => 0, 'orders_count' => 0];
            $rows[$key]['sales'] += (int) $group->sales;
            $rows[$key]['orders_count'] += (int) $group->orders_count;
        }

        $totalSales = array_sum(array_column($rows, 'sales'));
        $rows = array_map(fn (array $row) => $row + ['pct_of_sales' => $totalSales > 0 ? round($row['sales'] / $totalSales * 100, 2) : 0.0], array_values($rows));
        usort($rows, fn (array $a, array $b) => $b['sales'] <=> $a['sales']);

        return $rows;
    }

    /**
     * Affiliates tab — affiliate IS the grouping dimension here, so
     * an affiliate in $scope just narrows the breakdown to that one
     * row rather than being the usual whole-scope filter.
     */
    public function affiliateBreakdown(?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope): array
    {
        // A reseller-wallet order is its Reseller's, never its brand's (ADR-086 2026-10-25 addendum).
        $sales = $this->salesByGroup($this->scopedOrders($from, $toExclusive, $scope)->whereNull('wallet_reseller_id'), 'COALESCE(affiliate_id, 0)');
        $profitByAffiliate = $this->profitByGroup($from, $toExclusive, $scope, 'COALESCE(orders.affiliate_id, 0)', storefrontOnly: true);

        $affiliateIds = $sales->keys()->reject(fn ($id) => (int) $id === 0)->all();
        $affiliateNames = Affiliate::query()->whereIn('id', $affiliateIds)->pluck('business_name', 'id');

        $rows = [];

        foreach ($sales as $id => $row) {
            $idInt = (int) $id;
            $ordersCount = (int) $row->orders_count;
            $profit = $profitByAffiliate->get($id);

            $rows[] = [
                'affiliate_id' => $idInt ?: null,
                'affiliate_name' => $idInt ? ($affiliateNames[$idInt] ?? 'Unknown Affiliate') : 'Unknown Affiliate',
                'sales' => (int) $row->sales,
                'orders_count' => $ordersCount,
                'platform_profit' => $profit['platform'] ?? 0,
                'affiliate_profit' => $profit['affiliate'] ?? 0,
                'avg_order_value' => (int) round($row->sales / $ordersCount),
            ];
        }

        usort($rows, fn (array $a, array $b) => $b['sales'] <=> $a['sales']);

        return $rows;
    }

    /**
     * ADR-086 PR-2 — Reseller-wallet breakdown. `wallet_reseller_id` (ADR-
     * 072..075) is a column distinct from `affiliate_id`: a wallet order
     * is placed by a prepaid-wallet Reseller account, not an Affiliate
     * whitelabel brand. A wallet order's `affiliate_profit` is always 0
     * (no revenue-share channel — the reseller pays the wholesale price
     * and the platform keeps the full margin), so this breakdown only
     * ever reports platform profit, not an affiliate split.
     *
     * Unlike affiliateBreakdown(), the "not a wallet order" (key 0)
     * bucket is dropped rather than surfaced as "Unknown" — it's the
     * overwhelming majority of normal orders, already covered by
     * affiliateBreakdown()/the rest of Reports, and showing it here
     * as "Unknown Reseller" would misleadingly imply those sales are
     * reseller-channel activity. `withTrashed()` on the name lookup so a
     * since-removed reseller's historical sales keep their name, not
     * "Unknown Reseller".
     */
    public function resellerBreakdown(?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope): array
    {
        $sales = $this->salesByGroup($this->scopedOrders($from, $toExclusive, $scope), 'COALESCE(wallet_reseller_id, 0)');
        $profitByReseller = $this->profitByGroup($from, $toExclusive, $scope, 'COALESCE(orders.wallet_reseller_id, 0)');

        $resellerIds = $sales->keys()->reject(fn ($id) => (int) $id === 0)->all();
        $resellerNames = Reseller::query()->withTrashed()->whereIn('id', $resellerIds)->pluck('business_name', 'id');

        $rows = [];

        foreach ($sales as $id => $row) {
            $idInt = (int) $id;

            if ($idInt === 0) {
                continue;
            }

            $ordersCount = (int) $row->orders_count;
            $profit = $profitByReseller->get($id);

            $rows[] = [
                'reseller_id' => $idInt,
                'reseller_name' => $resellerNames[$idInt] ?? 'Unknown Reseller',
                'sales' => (int) $row->sales,
                'orders_count' => $ordersCount,
                'platform_profit' => $profit['platform'] ?? 0,
                'avg_order_value' => (int) round($row->sales / $ordersCount),
            ];
        }

        usort($rows, fn (array $a, array $b) => $b['sales'] <=> $a['sales']);

        return $rows;
    }

    /**
     * ADR-104 2026-10-08 addendum R15 — sales by channel, three exclusive
     * buckets checked in order: Reseller wallet (`wallet_reseller_id`;
     * these orders also carry the primary affiliate), Own brand (the
     * affiliate's `is_owned`), External affiliate. Buckets by the
     * affiliate's *current* `is_owned`, so flipping it re-buckets history
     * (accepted, labelled on the page).
     *
     * R16 — `reseller_wallet_by_placed_via` splits the wallet bucket by
     * door (API vs Bot).
     */
    public function channelBreakdown(?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope): array
    {
        $channelExpr = fn (string $t) => "CASE WHEN {$t}.wallet_reseller_id IS NOT NULL THEN 'reseller_wallet'"
            ." WHEN (SELECT a.is_owned FROM affiliates a WHERE a.id = {$t}.affiliate_id) = 1 THEN 'own_brand'"
            ." ELSE 'external_affiliate' END";

        $sales = $this->salesByGroup($this->scopedOrders($from, $toExclusive, $scope), $channelExpr('orders'));
        $profit = $this->profitByGroup($from, $toExclusive, $scope, $channelExpr('orders'));

        $channels = array_map(fn (string $channel) => [
            'channel' => $channel,
            'sales' => (int) ($sales->get($channel)->sales ?? 0),
            'orders_count' => (int) ($sales->get($channel)->orders_count ?? 0),
            'platform_profit' => $profit->get($channel)['platform'] ?? 0,
            'affiliate_profit' => $profit->get($channel)['affiliate'] ?? 0,
            // ADR-139 decision 24: only the wallet channel has a rebate.
            'reseller_rebates' => $channel === 'reseller_wallet' ? $this->resellerRebates($from, $toExclusive, $scope) : null,
        ], ['own_brand', 'reseller_wallet', 'external_affiliate']);

        $byPlacedVia = $this->salesByGroup(
            $this->scopedOrders($from, $toExclusive, $scope)->whereNotNull('wallet_reseller_id'),
            'placed_via',
        );

        return [
            'channels' => $channels,
            'reseller_wallet_by_placed_via' => $byPlacedVia->map(fn ($row, $placedVia) => [
                'placed_via' => $placedVia,
                'sales' => (int) $row->sales,
                'orders_count' => (int) $row->orders_count,
            ])->values()->all(),
        ];
    }

    /**
     * ADR-104 2026-10-08 addendum R5 — delivery outcomes per game among
     * paid orders, the per-game version of `orderStatusFunnel()`. Most
     * orders first.
     */
    public function deliveryByGame(?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope): array
    {
        $rows = $this->scopedOrders($from, $toExclusive, $scope)
            ->selectRaw(
                'COALESCE(game_id, 0) as game_key, COUNT(*) as total,'
                .' SUM(CASE WHEN delivery_status = ? THEN 1 ELSE 0 END) as delivered,'
                .' SUM(CASE WHEN delivery_status = ? THEN 1 ELSE 0 END) as failed,'
                .' SUM(CASE WHEN delivery_status = ? THEN 1 ELSE 0 END) as partially_delivered',
                [DeliveryStatus::Delivered->value, DeliveryStatus::Failed->value, DeliveryStatus::PartiallyDelivered->value],
            )
            ->groupBy('game_key')
            ->get();

        $games = Game::query()->whereIn('id', $rows->pluck('game_key')->reject(fn ($id) => (int) $id === 0))->get(['id', 'name', 'image_url'])->keyBy('id');

        return $rows->map(function ($row) use ($games) {
            $total = (int) $row->total;
            $delivered = (int) $row->delivered;
            $failed = (int) $row->failed;
            $partial = (int) $row->partially_delivered;
            $gameId = (int) $row->game_key;

            return [
                'game_id' => $gameId ?: null,
                'game_name' => $games[$gameId]->name ?? 'Unknown Game',
                'image_url' => $games[$gameId]->image_url ?? null,
                'total' => $total,
                'delivered' => $delivered,
                'failed' => $failed,
                'partially_delivered' => $partial,
                'in_progress' => $total - $delivered - $failed - $partial,
                'success_rate_pct' => round($delivered / $total * 100, 2),
            ];
        })->sortByDesc('total')->values()->all();
    }

    /**
     * Membership tab (ADR-027 continued addendum decision 15 / Phase
     * 6.5, grilled 2026-08-29, Q10) — splits Paid-order sales by
     * `pricing_basis` (member vs standard), plus the two figures that
     * make the Costco model legible in the money views:
     *
     * - Margin forgone = Σ(normal_selling_price − selling_price) over
     *   member orders — the discount the platform gave members in cash
     *   terms (member orders always stamp normal_selling_price as the
     *   counterfactual retail; standard orders have it null).
     * - Membership fee revenue = Σ ledger type=membership_fee, the
     *   subscription income the member registry books — scoped by the
     *   ledger entry's own created_at against the same report range,
     *   since a fee is not an order and has no paid_at.
     */
    public function membershipBreakdown(?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope): array
    {
        $member = PricingBasis::Member->value;
        $standard = PricingBasis::Standard->value;
        $nightMarket = PricingBasis::NightMarket->value;

        // A single aggregate pass, `pricing_basis` as the CASE-WHEN
        // discriminant instead of a GROUP BY — only 2 buckets, and this
        // avoids fetching every order row into PHP. `margin_forgone` is
        // (normal_selling_price - selling_price) floored at 0 via the
        // CASE itself (portable across MySQL/sqlite — no GREATEST()/MAX()
        // scalar-function mismatch between the two).
        //
        // 2026-09-21 fix (ADR-086 addendum) — `standard_sales` used to be
        // `pricing_basis != 'member'`, which silently absorbed
        // reseller-wallet and affiliate-wholesale-tier orders too (4
        // real values exist: standard/member/reseller-wallet/affiliate —
        // found live in prod: "Standard (guest)" was 93% wholesale
        // reseller volume). Now an exact `= 'standard'` match; the other
        // two non-member bases are excluded from this tab entirely —
        // they have their own dedicated breakdowns
        // (resellerBreakdown()/affiliateBreakdown()).
        $totals = $this->scopedOrders($from, $toExclusive, $scope)
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN pricing_basis = ? THEN final_amount ELSE 0 END), 0) as member_sales,'
                .' SUM(CASE WHEN pricing_basis = ? THEN 1 ELSE 0 END) as member_orders_count,'
                .' COALESCE(SUM(CASE WHEN pricing_basis = ? THEN final_amount ELSE 0 END), 0) as standard_sales,'
                .' SUM(CASE WHEN pricing_basis = ? THEN 1 ELSE 0 END) as standard_orders_count,'
                .' COALESCE(SUM(CASE WHEN pricing_basis = ? AND (COALESCE(normal_selling_price, 0) - COALESCE(selling_price, 0)) > 0'
                .' THEN (COALESCE(normal_selling_price, 0) - COALESCE(selling_price, 0)) ELSE 0 END), 0) as margin_forgone,'
                // ADR-141 decision 21: Night Market is its own bucket, its saving
                // (Standard counterfactual − card price) apart from the members'.
                .' COALESCE(SUM(CASE WHEN pricing_basis = ? THEN final_amount ELSE 0 END), 0) as night_market_sales,'
                .' SUM(CASE WHEN pricing_basis = ? THEN 1 ELSE 0 END) as night_market_orders_count,'
                .' COALESCE(SUM(CASE WHEN pricing_basis = ? AND (COALESCE(normal_selling_price, 0) - COALESCE(selling_price, 0)) > 0'
                .' THEN (COALESCE(normal_selling_price, 0) - COALESCE(selling_price, 0)) ELSE 0 END), 0) as night_market_saving',
                [$member, $member, $standard, $standard, $member, $nightMarket, $nightMarket, $nightMarket],
            )
            ->first();

        // 2026-09-21 fix (ADR-086 addendum) — this used to never apply
        // the affiliate filter at all, even though every other figure in this
        // breakdown does. Membership is genuinely per-affiliate
        // (`memberships.(affiliate_id, email)`, ADR-061 PR-B decision
        // 5), so joins through `memberships` on the ledger entry's own
        // `reference_id` (`reference_type='membership'`) the same way
        // the LLM Report Assistant's own `llm_report_membership_fees`
        // view already does — one source of truth for this join, not
        // two that can drift.
        $feeRevenueQuery = LedgerEntry::query()
            ->join('memberships', function ($join) {
                $join->on('memberships.id', '=', 'ledger_entries.reference_id')
                    ->where('ledger_entries.reference_type', '=', 'membership');
            })
            ->where('ledger_entries.type', 'membership_fee');

        if ($from !== null) {
            $feeRevenueQuery->where('ledger_entries.created_at', '>=', $from);
        }

        if ($toExclusive !== null) {
            $feeRevenueQuery->where('ledger_entries.created_at', '<', $toExclusive);
        }

        if ($scope->affiliateId !== null) {
            $feeRevenueQuery->where('memberships.affiliate_id', $scope->affiliateId);
        }

        if ($scope->region !== null) {
            $feeRevenueQuery->where('memberships.region', $scope->region->value);
        }

        return [
            'member_sales' => (int) $totals->member_sales,
            'member_orders_count' => (int) $totals->member_orders_count,
            'standard_sales' => (int) $totals->standard_sales,
            'standard_orders_count' => (int) $totals->standard_orders_count,
            'margin_forgone' => (int) $totals->margin_forgone,
            'membership_fee_revenue' => (int) $feeRevenueQuery->sum('amount'),
            'night_market_sales' => (int) $totals->night_market_sales,
            'night_market_orders_count' => (int) $totals->night_market_orders_count,
            'night_market_saving' => (int) $totals->night_market_saving,
        ];
    }

    /**
     * Orders tab — delivery-status funnel among Paid orders (payment
     * already scoped by scopedOrders()). Distinct from the full
     * actionable order list at /admin/orders — this is a health-at-a-
     * glance count, not a worklist.
     */
    public function orderStatusFunnel(?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope): array
    {
        $counts = $this->scopedOrders($from, $toExclusive, $scope)
            ->selectRaw('delivery_status, COUNT(*) as count')
            ->groupBy('delivery_status')
            ->pluck('count', 'delivery_status');

        $byStatus = [];
        $total = 0;

        foreach (DeliveryStatus::cases() as $status) {
            $count = (int) ($counts[$status->value] ?? 0);
            $byStatus[$status->value] = $count;
            $total += $count;
        }

        return [
            'total' => $total,
            'by_status' => $byStatus,
            'success_rate_pct' => $total > 0
                ? round($byStatus[DeliveryStatus::Delivered->value] / $total * 100, 2)
                : 0.0,
        ];
    }

    /**
     * ADR-104 2026-10-08 addendum R8/R9, revised 2026-10-09 — Orders tab
     * "Failed & compensated", one block per delivery status:
     *
     * - `failed`: the cash is a liability (owed back as store credit),
     *   never an expense; its profit is already 0 (`order_profit` is
     *   credited only on delivery), so nothing is netted from profit.
     * - `partially_delivered`: the compensation IS already deducted from
     *   that order's profit at settlement (OrderSettlementService).
     * - `other`: compensation on any other status (a late payment turns a
     *   compensated order NeedsReview), so no compensation goes missing.
     *
     * `awaiting_compensation` uses `Order::scopeNeedsAction()`, the same
     * scope as Orders' Need action pill. Scoped by the order's `paid_at` like every
     * Reports figure (the Monthly Summary scopes vouchers by their own
     * `created_at`; the two can differ across a month boundary).
     *
     * The three compensation columns are set-based mirrors of
     * `Order::cashCompensationSen()` (voucher + wallet refund) and
     * `compensationAmountSen()` (+ restored checkout voucher);
     * `ReportCompensationTest` holds them equal. `vouchers.order_id` and
     * `voucher_redemptions.order_id` are both unique, so SUM equals the
     * model's hasOne.
     */
    public function failedAndCompensated(?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope): array
    {
        $voucher = '(SELECT v.amount FROM vouchers v WHERE v.order_id = orders.id)';
        $walletRefund = Order::walletRefundSql();
        $restored = '(SELECT vr.restored_amount FROM voucher_redemptions vr WHERE vr.order_id = orders.id)';
        $compensation = "COALESCE({$voucher}, 0) + COALESCE({$walletRefund}, 0) + COALESCE({$restored}, 0)";

        $rows = $this->scopedOrders($from, $toExclusive, $scope)
            ->selectRaw(
                'delivery_status, COUNT(*) as order_count,'
                ." SUM(CASE WHEN {$compensation} > 0 THEN 1 ELSE 0 END) as compensated_count,"
                .' COALESCE(SUM(final_amount), 0) as paid_amount,'
                ." COALESCE(SUM({$voucher}), 0) as voucher_issued,"
                ." COALESCE(SUM({$walletRefund}), 0) as wallet_refund,"
                ." COALESCE(SUM({$restored}), 0) as voucher_restored",
            )
            ->groupBy('delivery_status')
            ->get()
            ->toBase() // Eloquent's only() filters by primary key, not by these status keys
            ->keyBy(fn ($row) => $row->delivery_status instanceof DeliveryStatus ? $row->delivery_status->value : $row->delivery_status);

        // Awaiting = Orders' Need action: the same scope, so the two counts cannot drift.
        // Joki included: Orders' tab leaves it to the Joki board (ADR-126 F4), money doesn't.
        $awaiting = $this->scopedOrders($from, $toExclusive, $scope)
            ->needsAction()
            ->selectRaw('delivery_status, COUNT(*) as n')
            ->groupBy('delivery_status')
            ->pluck('n', 'delivery_status');

        $block = function (array $statuses, bool $compensatedOnly) use ($rows, $awaiting): array {
            $picked = $rows->only($statuses);

            return [
                'count' => (int) $picked->sum($compensatedOnly ? 'compensated_count' : 'order_count'),
                'paid_amount' => $compensatedOnly ? 0 : (int) $picked->sum('paid_amount'),
                'voucher_issued' => (int) $picked->sum('voucher_issued'),
                'wallet_refund' => (int) $picked->sum('wallet_refund'),
                'voucher_restored' => (int) $picked->sum('voucher_restored'),
                'awaiting_compensation' => (int) collect($statuses)->sum(fn ($status) => $awaiting[$status] ?? 0),
            ];
        };

        $failed = DeliveryStatus::Failed->value;
        $partial = DeliveryStatus::PartiallyDelivered->value;

        return [
            'failed' => $block([$failed], false),
            'partially_delivered' => $block([$partial], false),
            // Compensation on any other status (e.g. a late payment on a
            // compensated order turns it NeedsReview), so none goes missing.
            'other' => $block($rows->keys()->diff([$failed, $partial])->values()->all(), true),
        ];
    }

    /**
     * ADR-104 2026-10-08 addendum R10, revised by ADR-127 (invariant 9) —
     * store credit still owed to customers now: the same vouchers and the
     * same rebuilt balance as Cash Position's claim. An admin-issued
     * (Path A) voucher counts too: the Monthly Summary expensed it when
     * issued, so what is unspent is owed. The affiliate filter is the
     * voucher's own brand; the region filter is its currency (a voucher is
     * spent only in its own, ADR-154 decision 23). `balanceAsOf()` is the
     * MYR book, so the sum never mixes currencies.
     */
    public function outstandingStoreCredit(ReportScope $scope): int
    {
        // Timestamps are whole seconds: include everything up to this one.
        $now = now()->addSecond()->startOfSecond();

        return (int) Voucher::query()
            ->outstandingAt($now)
            ->when($scope->affiliateId !== null, fn (Builder $q) => $q->where('affiliate_id', $scope->affiliateId))
            ->when($scope->region !== null, fn (Builder $q) => $q->where('currency', $scope->region->currency()))
            ->get()
            ->sum(fn (Voucher $voucher) => $voucher->balanceAsOf($now));
    }

    /**
     * RPT-3 export — one row per order (raw, not aggregated): the same
     * scope as summary(), joined to the order's actually-recognized
     * (ledger) profit rather than its cached column.
     */
    /**
     * ADR-086 export-widening follow-up (2026-09-11) — RPT-3's export is
     * meant to be a self-sufficient source for external pivot analysis
     * (Excel/Power BI), which the original 7-column shape couldn't
     * actually support: it had no Game/Payment Method/Pricing Basis/
     * Reseller columns, so none of those breakdowns could be reconstructed
     * from the exported file. Widened to carry every dimension the
     * on-screen breakdown tabs already group by. Column naming/values
     * deliberately mirror `Admin\OrderController`'s own detail response
     * (`game.name`, `package.name`, `wallet_reseller.business_name`) —
     * same terms an admin already knows from `/admin/orders`, not
     * export-only labels. `delivery_status` is included too: a paid
     * order's `platform_profit`/`affiliate_profit` here can legitimately
     * be RM0 while `/admin/orders` still shows its checkout-time-stamped
     * (non-ledger) snapshot for a failed delivery — this column is what
     * explains that discrepancy to whoever's reading the export.
     */
    public function exportRows(?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope): Collection
    {
        $orders = $this->scopedOrders($from, $toExclusive, $scope)
            ->with(['affiliate:id,business_name', 'game:id,name', 'package:id,name', 'walletReseller:id,business_name'])
            ->orderBy('paid_at')
            ->select([
                'id', 'order_number', 'paid_at', 'customer_email', 'final_amount',
                'affiliate_id', 'game_id', 'package_id', 'wallet_reseller_id',
                'payment_method', 'pricing_basis', 'delivery_status',
            ])
            // ADR-104 R8 revision — from the same seam as Paid sales, so the export can't drift from the page.
            ->selectRaw(Order::walletRefundSql().' as wallet_refund_sen, '.Order::netSalesSql().' as net_sales_sen')
            ->get();

        $profitByOrder = LedgerEntry::query()
            ->where('type', 'order_profit')
            ->where('reference_type', 'order')
            ->whereIn('reference_id', $orders->pluck('id'))
            ->get(['reference_id', 'owner_type', 'amount'])
            ->groupBy('reference_id');

        return $orders->map(function (Order $order) use ($profitByOrder) {
            $entries = $profitByOrder->get($order->id, collect());

            return [
                'order_number' => $order->order_number,
                'paid_at' => $order->paid_at?->setTimezone(MalaysiaTime::TIMEZONE)->toDateTimeString(),
                'customer_email' => $order->customer_email,
                'affiliate_name' => $order->affiliate?->business_name,
                'game_name' => $order->game?->name,
                'package_name' => $order->package?->name,
                'payment_method' => $order->payment_method,
                'pricing_basis' => $order->pricing_basis->label(),
                'reseller_name' => $order->walletReseller?->business_name,
                'delivery_status' => $order->delivery_status->value,
                'paid_amount' => $order->final_amount,
                'wallet_refund' => (int) $order->wallet_refund_sen,
                'net_sales' => (int) $order->net_sales_sen,
                'platform_profit' => (int) $entries->where('owner_type', LedgerOwnerType::Platform->value)->sum('amount'),
                'affiliate_profit' => (int) $entries->where('owner_type', LedgerOwnerType::Affiliate->value)->sum('amount'),
            ];
        });
    }

    /**
     * ADR-118 V14: the campaign scorecard, one row per campaign (with its
     * codes), for the range. Null bounds = cumulative.
     *
     * - Sales and profit are Reports' own: sales on `paid_at`, profit from
     *   the ledger on its recognition date. "Redeemed" orders carry the
     *   promo; "attributed only" are a KOL customer's later orders (V6).
     * - New customers are the committed redemptions whose order was paid in
     *   the range. Qualified = first order ≥ the panel minimum, or they
     *   bought again (any time since). Returned / 30-day repeat follow them.
     * - Fees are the accrued schedule for the months the range touches,
     *   never payment dates, so CAC doesn't spike in a prepaying month.
     *
     * ponytail: customer matching is a PHP pass over KOL orders through the
     * one PromoCustomer seam; fine at a few hundred KOL customers.
     *
     * @return array<int, array<string, mixed>> keyed by campaign id
     */
    public function campaignBreakdown(?CarbonImmutable $from, ?CarbonImmutable $toExclusive): array
    {
        $campaigns = Campaign::query()->with(['fees', 'promoCodes'])->orderBy('id')->get();
        $codeCampaign = $campaigns->flatMap(fn (Campaign $c) => $c->promoCodes->mapWithKeys(fn ($p) => [$p->id => $c->id]))->all();

        // code * 2 + (attributed only ? 1 : 0): two buckets per code in one grouped query.
        $key = 'orders.attributed_promo_code_id * 2 + CASE WHEN orders.promo_code_id IS NULL THEN 1 ELSE 0 END';
        $sales = $this->salesByGroup($this->scopedOrders($from, $toExclusive, ReportScope::all())->whereNotNull('attributed_promo_code_id'), $key);
        $profit = $this->profitByGroup($from, $toExclusive, ReportScope::all(), $key);

        $clicks = PromoCodeClick::query()
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($toExclusive, fn ($q) => $q->where('created_at', '<', $toExclusive))
            ->groupBy('promo_code_id')->selectRaw('promo_code_id, COUNT(*) as n')->pluck('n', 'promo_code_id');
        $discounts = app(RecognisedRevenue::class)->promoDiscountByCode($from, $toExclusive);

        $redemptions = PromoCodeRedemption::query()
            ->kept()
            ->whereHas('order', fn ($q) => $q->where('is_test', false)->whereNotNull('paid_at')
                ->when($from, fn ($q) => $q->where('paid_at', '>=', $from))
                ->when($toExclusive, fn ($q) => $q->where('paid_at', '<', $toExclusive)))
            ->with(['order.game:id,family', 'order.voucherRedemption.voucher'])
            ->get()
            ->groupBy('promo_code_id');
        // Every later order of a KOL customer, any date: "did they come back?"
        $laterOrders = Order::query()
            ->whereNotNull('attributed_promo_code_id')->whereNull('promo_code_id')
            ->where('is_test', false)->where('payment_status', PaymentStatus::Paid->value)
            ->with(['game:id,family', 'voucherRedemption.voucher'])
            ->get(['id', 'game_id', 'customer_email', 'customer_phone_msisdn', 'player_id', 'server_id', 'paid_at', 'attributed_promo_code_id', 'selling_price'])
            // ADR-153 decision 11: coming back on a marketing voucher alone is not a return.
            ->filter(fn (Order $o) => $o->selling_price - $o->marketingVoucherPaidSen() > 0)
            ->groupBy('attributed_promo_code_id');
        $voucherCost = $this->campaignVoucherCost($from, $toExclusive);

        $settings = PlatformSettings::current();
        $fees = app(CampaignFeeSchedule::class);
        $rows = [];

        foreach ($campaigns as $campaign) {
            $codes = [];
            $firsts = collect();

            foreach ($campaign->promoCodes as $code) {
                $redeemed = $sales->get($code->id * 2);
                $only = $sales->get($code->id * 2 + 1);
                $codeRedemptions = $redemptions->get($code->id, collect());
                $firsts = $firsts->concat($codeRedemptions->map(fn (PromoCodeRedemption $r) => [
                    'order' => $r->order,
                    'customer' => PromoCustomer::forOrder($r->order),
                    'later' => $laterOrders->get($code->id, collect()),
                ]));

                $codes[] = [
                    'promo_code_id' => $code->id,
                    'code' => $code->code,
                    'clicks' => (int) ($clicks[$code->id] ?? 0),
                    'redemptions' => $codeRedemptions->count(),
                    'new_customers' => $this->distinctCustomers($codeRedemptions->map(fn ($r) => PromoCustomer::forOrder($r->order))),
                    'sales_sen' => (int) ($redeemed->sales ?? 0) + (int) ($only->sales ?? 0),
                    'redeemed' => ['sales_sen' => (int) ($redeemed->sales ?? 0), 'profit_sen' => $profit->get($code->id * 2)['platform'] ?? 0, 'orders' => (int) ($redeemed->orders_count ?? 0)],
                    'attributed_only' => ['sales_sen' => (int) ($only->sales ?? 0), 'profit_sen' => $profit->get($code->id * 2 + 1)['platform'] ?? 0, 'orders' => (int) ($only->orders_count ?? 0)],
                    'discount_sen' => (int) ($discounts[$code->id] ?? 0),
                ];
            }

            $sum = fn (string $field, string $sub) => array_sum(array_map(fn ($c) => $c[$field][$sub], $codes));
            // ADR-153 decision 11: the customer's own spend, not what a marketing voucher paid.
            $paid = fn (Order $o) => (int) $o->selling_price - $o->marketingVoucherPaidSen();
            $firstValues = $firsts->map(fn ($f) => $paid($f['order']))->sort()->values();
            $returned = $firsts->map(fn ($f) => $f['later']
                ->filter(fn (Order $o) => $o->paid_at > $f['order']->paid_at && PromoCustomer::forOrder($o)->sameAs($f['customer']))
                ->min('paid_at'));
            $qualified = $firsts->filter(fn ($f, $i) => $paid($f['order']) >= $settings->campaign_qualified_min_sen || $returned[$i] !== null)->count();
            $feesSen = $this->campaignFeesIn($fees, $campaign, $from, $toExclusive);
            $voucherSen = (int) ($voucherCost[$campaign->id] ?? 0);
            $profitSen = $sum('redeemed', 'profit_sen') + $sum('attributed_only', 'profit_sen');

            $rows[$campaign->id] = [
                'clicks' => array_sum(array_column($codes, 'clicks')),
                'redemptions' => array_sum(array_column($codes, 'redemptions')),
                'new_customers' => $this->distinctCustomers($firsts->pluck('customer')),
                'qualified_new_customers' => $qualified,
                'median_first_order_sen' => $firstValues->isEmpty() ? null : (int) $firstValues->median(),
                'returned_customers' => $returned->filter()->count(),
                'repeat_30d_customers' => $returned->filter(fn ($at, $i) => $at !== null && $at->lte($firsts[$i]['order']->paid_at->copy()->addDays(30)))->count(),
                'redeemed' => ['sales_sen' => $sum('redeemed', 'sales_sen'), 'profit_sen' => $sum('redeemed', 'profit_sen'), 'orders' => $sum('redeemed', 'orders')],
                'attributed_only' => ['sales_sen' => $sum('attributed_only', 'sales_sen'), 'profit_sen' => $sum('attributed_only', 'profit_sen'), 'orders' => $sum('attributed_only', 'orders')],
                'discount_sen' => array_sum(array_column($codes, 'discount_sen')),
                'fees_accrued_sen' => $feesSen,
                // ADR-153 decision 12: charges less returns of the marketing vouchers given for it.
                'voucher_cost_sen' => $voucherSen,
                'cac_sen' => $qualified > 0 ? intdiv($feesSen + $voucherSen, $qualified) : null,
                'net_sen' => $profitSen - $feesSen - $voucherSen,
                'codes' => $codes,
            ];
        }

        return $rows;
    }

    /**
     * ADR-153 decision 12: per campaign, what its marketing vouchers cost
     * their envelope in the range (charges less returns), by posting date.
     *
     * @return Collection<int, int>
     */
    private function campaignVoucherCost(?CarbonImmutable $from, ?CarbonImmutable $toExclusive): Collection
    {
        return BudgetEnvelopePosting::query()
            ->join('vouchers', 'vouchers.id', '=', 'budget_envelope_postings.voucher_id')
            ->whereNotNull('vouchers.campaign_id')
            ->where('budget_envelope_postings.type', EnvelopePostingType::MarketingVoucher->value)
            ->when($from, fn ($q) => $q->whereDate('budget_envelope_postings.transaction_date', '>=', $from->setTimezone(MalaysiaTime::TIMEZONE)->toDateString()))
            ->when($toExclusive, fn ($q) => $q->whereDate('budget_envelope_postings.transaction_date', '<', $toExclusive->setTimezone(MalaysiaTime::TIMEZONE)->toDateString()))
            ->groupBy('vouchers.campaign_id')
            ->selectRaw('vouchers.campaign_id, -SUM(budget_envelope_postings.amount_sen) as cost')
            ->pluck('cost', 'campaign_id')
            ->map(fn ($sen) => (int) $sen);
    }

    /**
     * ADR-118 V25: who a campaign brought in, on the scorecard's own orders,
     * so its rows add up to the campaign's all-time sales.
     *
     * ponytail: the same PHP pass as campaignBreakdown(); fine at a few hundred KOL customers.
     *
     * @return list<array<string, mixed>>
     */
    public function campaignCustomers(Campaign $campaign): array
    {
        $codes = $campaign->promoCodes->pluck('code', 'id');

        $orders = $this->scopedOrders(null, null, ReportScope::all())
            ->whereIn('attributed_promo_code_id', $codes->keys())
            ->with('game:id,family')
            ->select(['id', 'order_number', 'game_id', 'customer_email', 'customer_phone', 'customer_phone_msisdn', 'player_id', 'server_id', 'paid_at', 'promo_code_id', 'attributed_promo_code_id'])
            ->selectRaw(Order::netSalesSql().' as net_sales_sen')
            ->get()
            ->keyBy('id');

        $unclaimed = $orders->whereNull('promo_code_id');

        return PromoCodeRedemption::query()
            ->kept()
            ->whereIn('promo_code_id', $codes->keys())
            ->whereIn('order_id', $orders->keys())
            ->orderBy('id')
            ->get()
            ->map(function (PromoCodeRedemption $redemption) use ($orders, $codes, &$unclaimed) {
                $first = $orders->get($redemption->order_id);
                $customer = PromoCustomer::forOrder($first);
                $later = $unclaimed->filter(fn (Order $o) => $o->attributed_promo_code_id === $redemption->promo_code_id
                    && PromoCustomer::forOrder($o)->sameAs($customer));
                $unclaimed = $unclaimed->diffKeys($later);

                return [
                    'email' => $first->customer_email,
                    'phone' => $first->customer_phone,
                    'code' => $codes->get($redemption->promo_code_id),
                    'first_order_number' => $first->order_number,
                    'first_paid_at' => $first->paid_at->toIso8601String(),
                    'first_order_sales_sen' => (int) $first->net_sales_sen,
                    'later_orders' => $later->count(),
                    'later_sales_sen' => (int) $later->sum('net_sales_sen'),
                    'last_paid_at' => ($later->max('paid_at') ?? $first->paid_at)->toIso8601String(),
                ];
            })
            ->values()
            ->all();
    }

    /** V5's identity seam: customers matching on any detail count once. */
    private function distinctCustomers(Collection $customers): int
    {
        $seen = [];

        foreach ($customers as $customer) {
            if (! collect($seen)->contains(fn (PromoCustomer $s) => $s->sameAs($customer))) {
                $seen[] = $customer;
            }
        }

        return count($seen);
    }

    /** V14: the accrued fee for every KL month the range touches (cumulative: through this month). */
    private function campaignFeesIn(CampaignFeeSchedule $fees, Campaign $campaign, ?CarbonImmutable $from, ?CarbonImmutable $toExclusive): int
    {
        $first = $campaign->fees->first()?->from_month;

        if ($first === null) {
            return 0;
        }

        $month = $from === null ? CarbonImmutable::parse($first) : $from->setTimezone(MalaysiaTime::TIMEZONE)->startOfMonth();
        $last = ($toExclusive === null ? CarbonImmutable::now(MalaysiaTime::TIMEZONE) : $toExclusive->subSecond()->setTimezone(MalaysiaTime::TIMEZONE))->startOfMonth();
        $total = 0;

        for (; $month->format('Y-m') <= $last->format('Y-m'); $month = $month->addMonthNoOverflow()) {
            $total += $fees->feeForMonth($campaign, $month->format('Y-m'));
        }

        return $total;
    }

    private function scopedOrders(?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope): Builder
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

    private function profitTotals(?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope): array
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

        $scope->applyToOrders($query);

        $totals = $query->selectRaw('ledger_entries.owner_type as owner_type, SUM(ledger_entries.amount) as total')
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
     * shared by every breakdown method above. `$groupExpr` is a fixed,
     * hardcoded-per-callsite SQL fragment — never user input.
     */
    private function salesByGroup(Builder $ordersQuery, string $groupExpr): Collection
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
    private function profitByGroup(?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope, string $groupExpr, bool $storefrontOnly = false): Collection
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

        $scope->applyToOrders($query);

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

    /**
     * Asia/Kuala_Lumpur (fixed UTC+8, no DST) day-bucket SQL expression
     * for a UTC `datetime` column. Driver-conditional because the fast
     * test suite runs sqlite (`phpunit.xml`) while production is MySQL —
     * `CONVERT_TZ()` doesn't exist in sqlite, and sqlite's date functions
     * don't exist in MySQL. `$column` is a fixed, hardcoded-per-callsite
     * identifier — never user input.
     */
    /** The KL hour (0-23) of a UTC timestamp column. */
    private function hourBucketExpr(string $column): string
    {
        return match (DB::connection()->getDriverName()) {
            'sqlite' => "CAST(strftime('%H', {$column}, '+8 hours') AS INTEGER)",
            default => "HOUR(CONVERT_TZ({$column}, '+00:00', '+08:00'))",
        };
    }

    private function dayBucketExpr(string $column): string
    {
        return MalaysiaTime::dateSql($column);
    }
}
