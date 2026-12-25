<?php

namespace App\Services\Report;

use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\SettledTransaction;
use App\Models\Voucher;
use App\Services\Accounting\SettlementMatchType;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Order\DeliveryStatus;
use App\Support\MalaysiaTime;
use App\Support\PeriodComparison;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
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
 * Breakdowns, bridges to the accounts and campaigns are beside this class:
 * `ReportBreakdowns`, `ReportBridges`, `CampaignReport`. All of them read
 * through `ReportQuery`, so there is one definition of a sale and of profit.
 */
final class ReportService
{
    public function __construct(
        private readonly ReportQuery $query,
        private readonly ReportBreakdowns $breakdowns,
    ) {}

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
            $firstPaidAt = $this->query->scopedOrders(null, $toExclusive, $scope)->min('paid_at');
            $from = ($firstPaidAt !== null
                ? CarbonImmutable::parse($firstPaidAt, 'UTC')->setTimezone(MalaysiaTime::TIMEZONE)->startOfDay()
                : $todayKl)->setTimezone('UTC');
        }

        return [$from, $toExclusive ?? $todayKl->addDay()->setTimezone('UTC')];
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
        [$from, $toExclusive] = ReportQuery::boundedRange($from, $toExclusive);

        $settledFx = SettledTransaction::query()
            ->settledIn($from, $toExclusive)
            ->when($scope->region !== null, fn (Builder $q) => $q->where('charge_currency', $scope->region->currency()))
            ->sum(DB::raw(SettledTransaction::FX_DIFFERENCE_SQL));

        $unsettled = $this->query->scopedOrders($from, $toExclusive, $scope)
            ->where('currency', '<>', 'MYR')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('chip_settled_transactions')
                ->where('matched_type', SettlementMatchType::Order->value)
                ->whereColumn('matched_id', 'orders.id'))
            ->count();

        return ['settled_fx_sen' => (int) $settledFx, 'unsettled_orders' => $unsettled];
    }

    public function summary(?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope): array
    {
        // One pass for the two aggregates (was a separate ->sum() and
        // ->count()); the latest-order row can't fold into a GROUP-less
        // aggregate, so it stays its own query — two, down from three.
        $totals = $this->query->scopedOrders($from, $toExclusive, $scope)
            ->selectRaw('COALESCE(SUM('.Order::netSalesSql().'), 0) as total_sales, COUNT(*) as orders_count, COALESCE(SUM(CASE WHEN cost_rate = ? THEN 1 ELSE 0 END), 0) as market_rate_orders', [Order::COST_RATE_MARKET])
            ->first();
        $totalSales = (int) $totals->total_sales;
        $ordersCount = (int) $totals->orders_count;

        $latest = $this->query->scopedOrders($from, $toExclusive, $scope)
            ->orderByDesc('paid_at')
            ->first(['id', 'order_number', 'paid_at', 'customer_email', 'final_amount']);

        $profit = $this->query->profitTotals($from, $toExclusive, $scope);

        return [
            'total_sales' => $totalSales,
            'orders_count' => $ordersCount,
            'platform_profit' => $profit['platform'],
            'affiliate_profit' => $profit['affiliate'],
            'margin_pct' => $totalSales > 0 ? round($profit['platform'] / $totalSales * 100, 2) : 0.0,
            'reseller_rebates' => $this->breakdowns->resellerRebates($from, $toExclusive, $scope),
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
        return ReportComparison::compareWith($from, $toExclusive, $monthToDate,
            fn ($prevFrom, $prevTo) => Arr::except($this->summary($prevFrom, $prevTo, $scope), 'latest_order'),
            function (array $previous) use ($current) {
                $changes = ReportComparison::changes($current, $previous, ['total_sales', 'orders_count', 'platform_profit', 'affiliate_profit', 'avg_order_value']);
                $changes['margin_pct'] = PeriodComparison::points($current['margin_pct'], $previous['margin_pct'], $previous['total_sales'] > 0);

                return $changes;
            },
        );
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
        $salesByDate = $this->query->salesByGroup($this->query->scopedOrders($from, $toExclusive, $scope), $this->query->dayBucketExpr('paid_at'));
        $profitByDate = $this->query->profitByGroup($from, $toExclusive, $scope, $this->query->dayBucketExpr(LedgerEntry::orderProfitDateSql()));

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
        $counts = $this->query->scopedOrders($from, $toExclusive, $scope)
            ->selectRaw($this->query->hourBucketExpr('paid_at').' as report_hour, COUNT(*) as orders_count')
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

        $topReseller = $this->breakdowns->resellerBreakdown($from, $toExclusive, $scope)[0] ?? null;

        $biggest = $this->query->scopedOrders($from, $toExclusive, $scope)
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
        $row = $this->query->scopedOrders($from, $toExclusive, $scope)
            ->selectRaw($this->query->dayBucketExpr('paid_at').' as report_key, SUM('.Order::netSalesSql().') as sales, COUNT(*) as orders_count')
            ->groupBy('report_key')
            ->orderByDesc('sales')
            ->orderBy('report_key')
            ->first();

        return $row === null ? null : ['date' => (string) $row->report_key, 'sales' => (int) $row->sales, 'orders_count' => (int) $row->orders_count];
    }

    /**
     * Orders tab — delivery-status funnel among Paid orders (payment
     * already scoped by scopedOrders()). Distinct from the full
     * actionable order list at /admin/orders — this is a health-at-a-
     * glance count, not a worklist.
     */
    public function orderStatusFunnel(?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope): array
    {
        $counts = $this->query->scopedOrders($from, $toExclusive, $scope)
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

        $rows = $this->query->scopedOrders($from, $toExclusive, $scope)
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
        $awaiting = $this->query->scopedOrders($from, $toExclusive, $scope)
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
     *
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
        $orders = $this->query->scopedOrders($from, $toExclusive, $scope)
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
}
