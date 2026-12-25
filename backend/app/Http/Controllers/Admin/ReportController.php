<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Affiliate;
use App\Services\Region\Region;
use App\Services\Report\ReportBreakdowns;
use App\Services\Report\ReportBridges;
use App\Services\Report\ReportScope;
use App\Services\Report\ReportService;
use App\Support\Csv;
use App\Support\MalaysiaTime;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * RPT-1..3 (docs/prd.md §6.9). See ReportService's own doc comment for
 * the sales/profit definitions grilled and pinned 2026-08-26 — this
 * controller only resolves request params into the service's params,
 * no calculation lives here.
 *
 * ADR-086 filter-unification follow-up (2026-09-11): the old separate
 * Year/Month picker is gone — every tab, `?from=`/`?to=` (KL calendar
 * dates, 'YYYY-MM-DD', both optional), resolved by `rangeFromRequest()`.
 * The trend chart alone gets `trendRangeFromRequest()`: "All time" runs
 * from the first paid order to today (ADR-104 R17), since
 * `ReportService::dailyTrend()` zero-fills a concrete range.
 */
class ReportController extends Controller
{
    public function __construct(
        private readonly ReportService $reports,
        private readonly ReportBreakdowns $breakdowns,
        private readonly ReportBridges $bridges,
    ) {}

    /**
     * Minimal affiliate list for the Reports filter dropdown only — full
     * Affiliates Management CRUD (§6.7) is Phase 2, not built yet.
     */
    public function affiliates(): JsonResponse
    {
        return response()->json(
            Affiliate::query()->orderBy('business_name')->get(['id', 'business_name']),
        );
    }

    /**
     * ADR-154 decision 28: the regions, from the one Region enum, for the
     * region filter (Reports and Orders) and the plan prices abroad
     * (Membership), so a new region appears in the admin by itself.
     */
    public function regions(): JsonResponse
    {
        return response()->json(array_map(
            fn (Region $r) => ['region' => $r->value, 'label' => $r->label(), 'currency' => $r->currency(), 'exponent' => $r->exponent()],
            Region::cases(),
        ));
    }

    /**
     * ADR-104 R12 — `?compare=previous` (same-length range immediately
     * before) or `?compare=month_to_date` (same days of last month). The
     * page picks the mode from its preset: dates alone can't tell "This
     * month" from a "Last 7 days" that happens to start on the 1st.
     */
    public function summary(Request $request): JsonResponse
    {
        return response()->json($this->withCompare($request, $this->reports->summary(...), $this->reports->summaryComparison(...)));
    }

    /** ADR-104 2026-10-15 — Dashboard Busy hours: paid orders per KL hour over the range. */
    public function busyHours(Request $request): JsonResponse
    {
        return response()->json(['hours' => $this->reports->busyHours(...[...$this->rangeFromRequest($request), $this->scope($request)])]);
    }

    /** ADR-104 2026-10-15 — Dashboard Highlights: best day, top reseller, biggest order. */
    public function highlights(Request $request): JsonResponse
    {
        return response()->json($this->reports->highlights(...[...$this->rangeFromRequest($request), $this->scope($request)]));
    }

    public function trend(Request $request): JsonResponse
    {
        [$from, $toExclusive] = $this->trendRangeFromRequest($request);

        return response()->json([
            'days' => $this->reports->dailyTrend($from, $toExclusive, $this->scope($request)),
        ]);
    }

    public function dailyBreakdown(Request $request): JsonResponse
    {
        [$from, $toExclusive] = $this->rangeFromRequest($request);

        return response()->json([
            'days' => $this->breakdowns->dailyBreakdown($from, $toExclusive, $this->scope($request)),
        ]);
    }

    /** ADR-104 2026-10-15 — `?compare=` adds each listed game's sales change (Dashboard Top games). */
    public function topGames(Request $request): JsonResponse
    {
        $request->validate(['compare' => ['nullable', 'in:previous,month_to_date']]);
        [$from, $toExclusive] = $this->rangeFromRequest($request);
        $scope = $this->scope($request);
        $games = $this->breakdowns->gameBreakdown($from, $toExclusive, $scope, (int) $request->query('limit', 5));
        $response = ['games' => $games];

        if ($request->filled('compare')) {
            $response['compare'] = $this->breakdowns->gameComparison(
                $games, $from, $toExclusive, $scope, $request->query('compare') === 'month_to_date',
            );
        }

        return response()->json($response);
    }

    public function gameBreakdown(Request $request): JsonResponse
    {
        [$from, $toExclusive] = $this->rangeFromRequest($request);

        return response()->json([
            'games' => $this->breakdowns->gameBreakdown($from, $toExclusive, $this->scope($request)),
        ]);
    }

    /** ADR-104 2026-11-03 addendum: best-selling products per game. */
    public function productBreakdown(Request $request): JsonResponse
    {
        [$from, $toExclusive] = $this->rangeFromRequest($request);

        return response()->json([
            'products' => $this->breakdowns->productBreakdown($from, $toExclusive, $this->scope($request)),
        ]);
    }

    public function paymentMethodBreakdown(Request $request): JsonResponse
    {
        [$from, $toExclusive] = $this->rangeFromRequest($request);

        return response()->json([
            'payment_methods' => $this->breakdowns->paymentMethodBreakdown($from, $toExclusive, $this->scope($request)),
        ]);
    }

    public function affiliateBreakdown(Request $request): JsonResponse
    {
        [$from, $toExclusive] = $this->rangeFromRequest($request);

        return response()->json([
            'affiliates' => $this->breakdowns->affiliateBreakdown($from, $toExclusive, $this->scope($request)),
        ]);
    }

    /** ADR-086 PR-2 — Reseller-wallet breakdown, distinct from Affiliate above. */
    public function resellerBreakdown(Request $request): JsonResponse
    {
        [$from, $toExclusive] = $this->rangeFromRequest($request);

        return response()->json([
            'resellers' => $this->breakdowns->resellerBreakdown($from, $toExclusive, $this->scope($request)),
        ]);
    }

    /** ADR-104 R15/R16 — sales by channel, plus the reseller-wallet API vs Bot split. */
    public function channelBreakdown(Request $request): JsonResponse
    {
        return response()->json($this->withCompare($request, $this->breakdowns->channelBreakdown(...), $this->breakdowns->channelComparison(...)));
    }

    public function deliveryByGame(Request $request): JsonResponse
    {
        [$from, $toExclusive] = $this->rangeFromRequest($request);

        return response()->json([
            'games' => $this->breakdowns->deliveryByGame($from, $toExclusive, $this->scope($request)),
        ]);
    }

    /** ADR-104 R7 — the bridges are company-wide only, so null under an affiliate or region filter (the page says why); the FX card beside them follows the region (ADR-154 decision 28). */
    public function accountingBridge(Request $request): JsonResponse
    {
        [$from, $toExclusive] = $this->rangeFromRequest($request);
        $scope = $this->scope($request);
        $companyWide = $scope->isCompanyWide();

        return response()->json([
            'bridge' => $companyWide ? $this->bridges->accountingBridge($from, $toExclusive) : null,
            'profit_bridge' => $companyWide ? $this->bridges->profitBridge($from, $toExclusive) : null,
            'foreign_exchange' => $this->reports->foreignExchange($from, $toExclusive, $scope),
        ]);
    }

    /** ADR-104 R8–R10 — failed orders and their compensation, plus store credit still owed (as of now). */
    public function failedCompensated(Request $request): JsonResponse
    {
        [$from, $toExclusive] = $this->rangeFromRequest($request);
        $scope = $this->scope($request);

        return response()->json([
            ...$this->reports->failedAndCompensated($from, $toExclusive, $scope),
            'outstanding_store_credit' => $this->reports->outstandingStoreCredit($scope),
            'outstanding_store_credit_as_of' => now()->toIso8601String(),
        ]);
    }

    public function orderStatusFunnel(Request $request): JsonResponse
    {
        [$from, $toExclusive] = $this->rangeFromRequest($request);

        return response()->json(
            $this->reports->orderStatusFunnel($from, $toExclusive, $this->scope($request)),
        );
    }

    public function membershipBreakdown(Request $request): JsonResponse
    {
        return response()->json($this->withCompare($request, $this->breakdowns->membershipBreakdown(...), $this->breakdowns->membershipComparison(...)));
    }

    public function export(Request $request): JsonResponse|StreamedResponse|Response
    {
        [$from, $toExclusive] = $this->rangeFromRequest($request);

        $scope = $this->scope($request);
        $rows = $this->reports->exportRows($from, $toExclusive, $scope)->all();

        $format = $request->query('format', 'csv');
        $rangeLabel = $this->rangeLabel($from, $toExclusive);
        $affiliateLabel = $scope->affiliateId ? Affiliate::query()->find($scope->affiliateId)?->business_name : null;
        $rangeLabel .= $scope->region ? ' · '.$scope->region->label() : '';

        // ADR-139 decision 24: the rebate is month-level, so it is a closing line, never in an order's row.
        $rebates = $this->breakdowns->resellerRebates($from, $toExclusive, $scope) ?: null;

        return $format === 'pdf'
            ? $this->exportPdf($rows, $rangeLabel, $affiliateLabel, $rebates)
            : $this->exportCsv($rows, $rangeLabel, $rebates);
    }

    /**
     * `$fetch` over the request's range, plus its Compare block (`$compare`)
     * when `?compare=` asks for one.
     */
    private function withCompare(Request $request, \Closure $fetch, \Closure $compare): array
    {
        $request->validate(['compare' => ['nullable', 'in:previous,month_to_date']]);
        [$from, $toExclusive] = $this->rangeFromRequest($request);
        $scope = $this->scope($request);
        $current = $fetch($from, $toExclusive, $scope);

        if ($request->filled('compare')) {
            $current['compare'] = $compare(
                $current, $from, $toExclusive, $scope, $request->query('compare') === 'month_to_date',
            );
        }

        return $current;
    }

    /** An unknown region is refused, never ignored: ignoring it would show company figures as if filtered. */
    private function scope(Request $request): ReportScope
    {
        $request->validate(['region' => ['nullable', Rule::enum(Region::class)]]);

        return new ReportScope(
            affiliateId: $request->filled('affiliate_id') ? (int) $request->query('affiliate_id') : null,
            region: $request->filled('region') ? Region::from($request->query('region')) : null,
        );
    }

    private function rangeFromRequest(Request $request): array
    {
        return $this->reports->dateRangeFromDates(
            $request->filled('from') ? $request->query('from') : null,
            $request->filled('to') ? $request->query('to') : null,
        );
    }

    /** ADR-104 R17 — the trend chart's range: "All time" runs from the first paid order. */
    private function trendRangeFromRequest(Request $request): array
    {
        return $this->reports->trendRange(...[...$this->rangeFromRequest($request), $this->scope($request)]);
    }

    private function rangeLabel(?CarbonImmutable $from, ?CarbonImmutable $toExclusive): string
    {
        if ($from === null || $toExclusive === null) {
            return 'All time';
        }

        $fromKl = $from->setTimezone(MalaysiaTime::TIMEZONE)->toDateString();
        $toKl = $toExclusive->subDay()->setTimezone(MalaysiaTime::TIMEZONE)->toDateString();

        return $fromKl === $toKl ? $fromKl : "{$fromKl}_to_{$toKl}";
    }

    private function exportCsv(array $rows, string $rangeLabel, ?int $resellerRebates): StreamedResponse
    {
        $filename = 'sales-report-'.str_replace(' ', '-', strtolower($rangeLabel)).'.csv';

        return response()->streamDownload(function () use ($rows, $resellerRebates) {
            $out = fopen('php://output', 'w');
            Csv::put($out, [
                'Order #', 'Paid At', 'Customer', 'Affiliate', 'Game', 'Package', 'Payment Method',
                'Pricing Basis', 'Reseller', 'Delivery Status', 'Paid (RM)', 'Wallet Refund (RM)', 'Paid Sales (RM)',
                'Platform Profit (RM)', 'Affiliate Profit (RM)',
            ]);

            foreach ($rows as $row) {
                Csv::put($out, [
                    $row['order_number'],
                    $row['paid_at'],
                    $row['customer_email'],
                    $row['affiliate_name'] ?? '',
                    $row['game_name'] ?? '',
                    $row['package_name'] ?? '',
                    $row['payment_method'] ?? '',
                    $row['pricing_basis'],
                    $row['reseller_name'] ?? '',
                    $row['delivery_status'],
                    number_format($row['paid_amount'] / 100, 2, '.', ''),
                    number_format($row['wallet_refund'] / 100, 2, '.', ''),
                    number_format($row['net_sales'] / 100, 2, '.', ''),
                    number_format($row['platform_profit'] / 100, 2, '.', ''),
                    number_format($row['affiliate_profit'] / 100, 2, '.', ''),
                ]);
            }

            if ($resellerRebates !== null) {
                // Under Platform Profit, negative: a reduction of revenue (ADR-139 decision 20).
                Csv::put($out, ['Reseller rebates (month-level revenue reduction; not in the rows above)', '', '', '', '', '', '', '', '', '', '', '', '', number_format(-$resellerRebates / 100, 2, '.', ''), '']);
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    private function exportPdf(array $rows, string $rangeLabel, ?string $affiliateLabel, ?int $resellerRebates): Response
    {
        $filename = 'sales-report-'.str_replace(' ', '-', strtolower($rangeLabel)).'.pdf';

        // Landscape — the widened 13-column export (added 2026-09-11)
        // doesn't fit a portrait page legibly.
        return Pdf::loadView('reports.export-pdf', [
            'rows' => $rows,
            'rangeLabel' => $rangeLabel,
            'affiliateLabel' => $affiliateLabel,
            'resellerRebates' => $resellerRebates,
        ])->setPaper('a4', 'landscape')->download($filename);
    }
}
