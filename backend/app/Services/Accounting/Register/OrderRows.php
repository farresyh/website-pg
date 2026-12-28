<?php

namespace App\Services\Accounting\Register;

use App\Models\LedgerEntry;
use App\Models\Order;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Order\OrderCost;
use App\Services\Order\PaymentStatus;
use App\Support\MalaysiaTime;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/** Transaction Register rows for paid orders: the payment, a later recognition, a manual profit correction. */
final class OrderRows
{
    /** @return list<array<string, mixed>> */
    public function rows(?CarbonInterface $from, ?CarbonInterface $toExclusive): array
    {
        return [
            ...$this->orderRows($from, $toExclusive),
            ...$this->orderRecognitionRows($from, $toExclusive),
            ...$this->orderProfitCorrectionRows($from, $toExclusive),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function orderRows(?CarbonInterface $from, ?CarbonInterface $toExclusive): array
    {
        $orders = Order::query()
            // OrderCost::sen() reads combo legs and, for a partial, its compensation.
            ->with(['supplier', 'deliveryLegs.componentPackage:id,cost_price', 'voucher', 'voucherRedemption'])
            ->where('is_test', false)
            ->where('payment_status', PaymentStatus::Paid->value)
            ->when($from, fn ($q) => $q->where('paid_at', '>=', $from))
            ->when($toExclusive, fn ($q) => $q->where('paid_at', '<', $toExclusive))
            ->get();

        $realizedProfitByOrderId = self::realizedProfit($orders);

        return $orders
            ->map(fn (Order $order) => [
                'date' => $order->paid_at?->toIso8601String() ?? $order->created_at->toIso8601String(),
                // ADR-127 P1: cost and net appear here only when the order was
                // recognised in its paid month; otherwise they are their own
                // `order_recognised` row, so this month's export never changes later.
                'type' => 'order',
                'reference' => $order->order_number,
                'description' => 'Order '.$order->order_number,
                'supplier' => $order->supplier?->name,
                // ADR-154 2026-12-17 pre-launch addendum, point 9: a foreign order names what the payer
                // was charged, as a supplier transfer does; every *_sen column stays the MYR book.
                'currency' => $order->expectedCharge()->currency,
                'gross_sen' => $order->selling_price,
                // ADR-083 2026-11-25 addendum, decision 10: what the customer was charged, and how it got there.
                'voucher_applied_sen' => (int) $order->voucher_discount,
                'promo_sen' => (int) $order->promo_discount_sen,
                'charged_sen' => (int) $order->final_amount,
                'gateway_transaction_id' => $order->fundingSource() === $order->payment_gateway ? $order->payment_ref : null,
                'fee_sen' => $order->transaction_fee,
                // 2026-09-30 audit fix: `cost_price` is a checkout-time
                // catalog snapshot, not proof the supplier was actually
                // charged — `SupplierFundingService::recordOrderDrawdown()`
                // only ever runs on a *successful* delivery
                // (`OrderFulfillmentService::fulfill()`'s success branch).
                // A paid-but-undelivered/failed order never drew down real
                // supplier cost, so showing `cost_price` here would invent
                // a COGS figure that was never actually spent — the same
                // `delivery_status = Delivered` gate
                // `MonthlyAccountingSummaryService::cogs()` already uses.
                // ADR-094 decision 41: a partial delivery drew down only its delivered legs.
                // §16 item 115: the cost its profit used (ADR-111), never the checkout estimate.
                'cost_sen' => self::recognisedInPaidMonth($order) ? OrderCost::sen($order) : null,
                // ADR-134 decision 13: the rate that cost is at, market before ADR-134, landed after.
                'cost_rate' => self::recognisedInPaidMonth($order) ? $order->cost_rate : null,
                'net_sen' => self::recognisedInPaidMonth($order) ? (int) ($realizedProfitByOrderId[$order->id] ?? 0) : 0,
                'amount_foreign' => $order->isForeign() ? Money::decimal($order->expectedCharge()) : null,
                'status' => 'active',
                // 2026-09-30 audit fix: a reseller wallet-paid order's
                // `gross_sen` is spend from an *already-collected* wallet
                // balance, not a fresh bank inflow the way a CHIP-paid
                // order's is — summing the Gross column across both kinds
                // double-counts the same cash. This surfaces the
                // distinction as its own machine-readable field (mirrors
                // `status` already being a column, not text baked into
                // `description`) rather than a free-text label.
                'funding_source' => $order->fundingSource(),
            ])
            ->all();
    }

    /**
     * ADR-127 P1: an order recognised in a later month than it was paid
     * (a joki, a manual or late delivery, a late settlement) gets its cost
     * and net here, dated when it was recognised; its `order` row keeps
     * only the money received.
     *
     * @return list<array<string, mixed>>
     */
    private function orderRecognitionRows(?CarbonInterface $from, ?CarbonInterface $toExclusive): array
    {
        $orders = Order::query()
            ->with(['supplier', 'deliveryLegs.componentPackage:id,cost_price', 'voucher', 'voucherRedemption'])
            ->where('is_test', false)
            ->where('payment_status', PaymentStatus::Paid->value)
            ->whereNotNull('recognised_at')
            ->when($from, fn ($q) => $q->where('recognised_at', '>=', $from))
            ->when($toExclusive, fn ($q) => $q->where('recognised_at', '<', $toExclusive))
            ->get()
            ->reject(fn (Order $order) => self::recognisedInPaidMonth($order));

        $realizedProfitByOrderId = self::realizedProfit($orders);

        return $orders
            ->map(fn (Order $order) => [
                'date' => $order->recognised_at->toIso8601String(),
                'type' => 'order_recognised',
                'reference' => $order->order_number,
                'description' => 'Order '.$order->order_number.' recognised (paid '.$order->paid_at->copy()->setTimezone(MalaysiaTime::TIMEZONE)->format('j M Y').')',
                'supplier' => $order->supplier?->name,
                'currency' => 'MYR',
                'gross_sen' => null,
                'fee_sen' => null,
                'cost_sen' => OrderCost::sen($order),
                'cost_rate' => $order->cost_rate,
                'net_sen' => (int) ($realizedProfitByOrderId[$order->id] ?? 0),
                'amount_foreign' => null,
                'status' => 'active',
                'funding_source' => $order->fundingSource(),
            ])
            ->values()
            ->all();
    }

    /**
     * `Order.platform_profit` is stamped at checkout time, before the
     * delivery outcome is known — reading it directly here would be
     * the exact anti-pattern ReportQuery::profitTotals() and
     * DashboardService::summary() both exist to avoid (a
     * paid-but-undelivered — or never-delivered — order would show a
     * "net" it never actually earned). `ledger_entries` (type
     * order_profit, credited only on delivery, ADR-024) is the real
     * source of truth; batch-fetched here rather than N+1 queries.
     * ADR-083 2026-10-18 addendum: only the automatic credit
     * (`reason` null — at most one per order, the `dedupe_key`
     * backstop). A manual correction is its own row in
     * `orderProfitCorrectionRows()`, dated when it was made.
     *
     * @param  Collection<int, Order>  $orders
     * @return Collection<int, int|string> by order id
     */
    private static function realizedProfit(Collection $orders): Collection
    {
        return LedgerEntry::query()
            ->where('type', 'order_profit')
            ->where('owner_type', LedgerOwnerType::Platform->value)
            ->where('reference_type', 'order')
            ->whereNull('reason')
            ->whereIntegerInRaw('reference_id', $orders->pluck('id'))
            ->selectRaw('reference_id, SUM(amount) as total')
            ->groupBy('reference_id')
            ->pluck('total', 'reference_id');
    }

    private static function recognisedInPaidMonth(Order $order): bool
    {
        return $order->recognised_at !== null && $order->paid_at !== null
            && $order->recognised_at->copy()->setTimezone(MalaysiaTime::TIMEZONE)->format('Y-m') === $order->paid_at->copy()->setTimezone(MalaysiaTime::TIMEZONE)->format('Y-m');
    }

    /**
     * ADR-083 2026-10-18 addendum: a manual platform `order_profit`
     * correction (a ledger row with a `reason`, e.g. order 15's −10 sen
     * ADR-105 fix) is its own row, dated at its own `created_at` — the
     * same "never rewrite history" rule `SupplierRows::supplierAdjustmentRows()`
     * follows. A correction made after a month closes lands in the month
     * it was made (MPERS s.10 / IAS 8: an immaterial error is corrected
     * in the current period), so a closed month's export never changes.
     * Per order, the order row plus these rows = the platform ledger sum.
     *
     * @return list<array<string, mixed>>
     */
    private function orderProfitCorrectionRows(?CarbonInterface $from, ?CarbonInterface $toExclusive): array
    {
        $entries = LedgerEntry::query()
            ->where('type', 'order_profit')
            ->where('owner_type', LedgerOwnerType::Platform->value)
            ->where('reference_type', 'order')
            ->whereNotNull('reason')
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($toExclusive, fn ($q) => $q->where('created_at', '<', $toExclusive))
            ->get();

        $orderNumbersById = Order::query()
            ->whereIntegerInRaw('id', $entries->pluck('reference_id')->unique())
            ->where('is_test', false)
            ->pluck('order_number', 'id');

        return $entries
            ->filter(fn (LedgerEntry $entry) => $orderNumbersById->has($entry->reference_id))
            ->map(fn (LedgerEntry $entry) => RegisterRow::of([
                'date' => $entry->created_at->toIso8601String(),
                'type' => 'order_profit_correction',
                'reference' => $orderNumbersById[$entry->reference_id],
                'description' => "Order profit correction (ledger entry #{$entry->id}) — {$entry->reason}",
                'net_sen' => $entry->amount,
            ]))
            ->values()
            ->all();
    }
}
