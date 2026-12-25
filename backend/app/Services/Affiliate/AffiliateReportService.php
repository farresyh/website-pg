<?php

namespace App\Services\Affiliate;

use App\Models\Affiliate;
use App\Models\PaymentMethod;
use App\Services\CustomerAnalytics\CustomerAnalyticsService;
use App\Services\CustomerAnalytics\CustomerFilters;
use App\Services\Report\ReportBreakdowns;
use App\Services\Report\ReportScope;
use App\Services\Report\ReportService;
use App\Support\PeriodComparison;
use Carbon\CarbonImmutable;

/**
 * ADR-149: the one reader behind the affiliate portal's Reports page and its
 * dashboard sales figures. Every number comes from ReportService (sales,
 * ledger profit by recognition date) or CustomerAnalyticsService (brand-
 * scoped customers), so there is no second definition of any figure.
 *
 * Every block is built field by field (decision 4): a field ReportService
 * adds for the admin never reaches the portal unless it is named here. The
 * platform's profit, margin and cost are never named. An owned brand has no
 * markup, so its earnings are null rather than 0 (decision 20).
 *
 * ponytail: about 20 queries over the brand's paid orders per request, no
 * cache. Add a short per-affiliate cache when Pulse shows it over 500 ms.
 */
final class AffiliateReportService
{
    private const TOP = 10;

    public function __construct(
        private readonly ReportService $reports,
        private readonly ReportBreakdowns $breakdowns,
        private readonly CustomerAnalyticsService $customers,
    ) {}

    /** @return array<string, mixed> */
    public function report(Affiliate $affiliate, ?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ?string $compare): array
    {
        $id = $affiliate->id;
        $scope = new ReportScope(affiliateId: $id);
        $earns = ! $affiliate->is_owned;
        $earnings = fn (array $row): ?int => $earns ? (int) $row['affiliate_profit'] : null;
        $summary = $this->summary($affiliate, $from, $toExclusive);
        [$trendFrom, $trendTo] = $this->reports->trendRange($from, $toExclusive, $scope);
        $highlights = $this->reports->highlights($from, $toExclusive, $scope);
        $outcome = $this->reports->orderStatusFunnel($from, $toExclusive, $scope);
        $filters = CustomerFilters::forBrand($id, $from, $toExclusive);

        return [
            'summary' => [...$summary, 'compare' => $compare === null ? null : $this->compare($affiliate, $summary, $from, $toExclusive, $compare === 'month_to_date')],
            'trend' => array_map(fn (array $day) => ['date' => $day['date'], 'sales' => $day['sales'], 'orders' => $day['orders_count']], $this->reports->dailyTrend($trendFrom, $trendTo, $scope)),
            'busy_hours' => array_map(fn (array $h) => ['hour' => $h['hour'], 'orders' => $h['orders_count']], $this->reports->busyHours($from, $toExclusive, $scope)),
            'highlights' => [
                'best_day' => $highlights['best_day'] === null ? null : ['date' => $highlights['best_day']['date'], 'sales' => $highlights['best_day']['sales'], 'orders' => $highlights['best_day']['orders_count']],
                'biggest_order' => $highlights['biggest_order'] === null ? null : [
                    'order_number' => $highlights['biggest_order']['order_number'],
                    'amount' => $highlights['biggest_order']['amount'],
                    'game_name' => $highlights['biggest_order']['game_name'],
                    'package_name' => $highlights['biggest_order']['package_name'],
                ],
            ],
            'games' => array_map(fn (array $g) => [
                'game_name' => $g['game_name'],
                'image_url' => $g['image_url'],
                'sales' => $g['sales'],
                'orders' => $g['orders_count'],
                'earnings' => $earnings($g),
                'pct_of_sales' => $g['pct_of_sales'],
            ], $this->breakdowns->gameBreakdown($from, $toExclusive, $scope, self::TOP)),
            'products' => array_map(fn (array $p) => [
                'game_name' => $p['game_name'],
                'product_name' => $p['product_name'],
                'sales' => $p['sales'],
                'orders' => $p['orders_count'],
                'earnings' => $earnings($p),
            ], array_slice($this->breakdowns->productBreakdown($from, $toExclusive, $scope), 0, self::TOP)),
            'payment_methods' => $this->paymentMethods($from, $toExclusive, $id),
            'customers' => [
                ...$this->customers->segmentSplit($filters),
                'top' => array_map(fn (array $c) => [
                    'customer_email' => $c['customer_email'],
                    'customer_name' => $c['customer_name'],
                    'segment' => $c['segment'],
                    'orders_count' => $c['orders_count'],
                    'total_spent' => $c['total_spent'],
                    'last_order_at' => $c['last_order_at'],
                ], $this->customers->customers($filters, 'total_spent', 1, self::TOP)->items()),
            ],
            'outcome' => [
                'total' => $outcome['total'],
                'by_status' => $outcome['by_status'],
                'success_rate_pct' => $outcome['success_rate_pct'],
            ],
        ];
    }

    /**
     * The summary KPIs; also the dashboard's Sales today / this month
     * (decision 19), so both screens show one count.
     *
     * @return array{sales: int, orders: int, avg_order_value: int, earnings: int|null, customers: int, repeat_customer_pct: float}
     */
    public function summary(Affiliate $affiliate, ?CarbonImmutable $from, ?CarbonImmutable $toExclusive): array
    {
        $totals = $this->reports->summary($from, $toExclusive, new ReportScope(affiliateId: $affiliate->id));
        $customers = $this->customers->stats(CustomerFilters::forBrand($affiliate->id, $from, $toExclusive));

        return [
            'sales' => $totals['total_sales'],
            'orders' => $totals['orders_count'],
            'avg_order_value' => $totals['avg_order_value'],
            'earnings' => $affiliate->is_owned ? null : $totals['affiliate_profit'],
            'customers' => $customers['total_customers'],
            'repeat_customer_pct' => $customers['repeat_rate_pct'],
        ];
    }

    /**
     * Summary KPIs against the previous range (ADR-104 R12 rules, through
     * PeriodComparison). Null for an unbounded range.
     *
     * @param  array<string, mixed>  $current
     * @return array<string, mixed>|null
     */
    private function compare(Affiliate $affiliate, array $current, ?CarbonImmutable $from, ?CarbonImmutable $toExclusive, bool $monthToDate): ?array
    {
        if ($from === null || $toExclusive === null) {
            return null;
        }

        [$prevFrom, $prevTo] = PeriodComparison::previousRange($from, $toExclusive, $monthToDate);
        $previous = $this->summary($affiliate, $prevFrom, $prevTo);
        $changes = [];

        foreach (['sales', 'orders', 'avg_order_value', 'earnings', 'customers'] as $key) {
            $changes[$key] = $current[$key] === null ? null : PeriodComparison::change($current[$key], $previous[$key]);
        }

        return ['previous_range' => PeriodComparison::rangeLabel($prevFrom, $prevTo), 'changes' => $changes];
    }

    /**
     * By category only, never which e-wallet or gateway (ADR-001): the admin
     * breakdown's per-method rows of one category merge back into one row,
     * named by the backend (ADR-022 2026-12-11 PayLater addendum, decision 10).
     *
     * @return list<array{payment_method: string, payment_method_label: string, sales: int, orders: int, pct_of_sales: float}>
     */
    private function paymentMethods(?CarbonImmutable $from, ?CarbonImmutable $toExclusive, int $affiliateId): array
    {
        $rows = [];
        foreach ($this->breakdowns->paymentMethodBreakdown($from, $toExclusive, new ReportScope(affiliateId: $affiliateId)) as $m) {
            $rows[$m['payment_method']] ??= ['payment_method' => $m['payment_method'], 'payment_method_label' => PaymentMethod::orderMethodLabel($m['payment_method']), 'sales' => 0, 'orders' => 0, 'pct_of_sales' => 0.0];
            $rows[$m['payment_method']]['sales'] += $m['sales'];
            $rows[$m['payment_method']]['orders'] += $m['orders_count'];
            $rows[$m['payment_method']]['pct_of_sales'] = round($rows[$m['payment_method']]['pct_of_sales'] + $m['pct_of_sales'], 2);
        }
        $rows = array_values($rows);
        usort($rows, fn (array $a, array $b) => $b['sales'] <=> $a['sales']);

        return $rows;
    }
}
