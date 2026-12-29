<?php

namespace App\Services\Report;

use App\Models\Order;
use App\Services\Accounting\MonthlyAccountingSummaryService;
use App\Services\Accounting\RecognisedRevenue;
use App\Services\Order\PaymentStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Walks a Reports figure to the accounts' own, line by line. Company-wide
 * only: the books have no affiliate or region.
 */
final class ReportBridges
{
    public function __construct(private readonly ReportQuery $query) {}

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
        [$from, $toExclusive] = ReportQuery::boundedRange($from, $toExclusive);
        $lines = app(MonthlyAccountingSummaryService::class)->profitLines(Carbon::instance($from), Carbon::instance($toExclusive));
        $ownerProfit = $this->query->profitTotals($from, $toExclusive, ReportScope::all())['platform'];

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

        $totals = $this->query->scopedOrders($from, $toExclusive, ReportScope::all())
            ->selectRaw('COALESCE(SUM('.Order::netSalesSql().'), 0) as paid_sales, COALESCE(SUM(transaction_fee), 0) as fees, COALESCE(SUM(voucher_discount), 0) as discounts')
            ->first();

        $notRecognised = (int) $this->query->scopedOrders($from, $toExclusive, ReportScope::all())
            ->whereIntegerNotInRaw('id', $recognisedIds)
            ->sum(DB::raw($netSelling));

        $paidInRange = $this->query->scopedOrders($from, $toExclusive, ReportScope::all())->pluck('id')->all();
        $fromOtherPeriods = (int) $this->query->scopedOrders(null, null, ReportScope::all())
            ->whereIntegerInRaw('id', $recognisedIds)
            ->whereIntegerNotInRaw('id', $paidInRange)
            ->sum(DB::raw($netSelling));

        $settledNetSelling = (int) Order::query()
            ->whereIntegerInRaw('id', $settledPartials->pluck('id'))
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
}
