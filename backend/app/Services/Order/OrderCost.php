<?php

namespace App\Services\Order;

use App\Models\Order;
use App\Models\OrderDeliveryLeg;
use App\Models\OrderResendAttempt;
use Illuminate\Support\Collection;

/**
 * What an order cost the platform: the figure its stored profit rests on, and
 * whether that figure is the supplier's real price or an estimate (ADR-111).
 * Read from the order and its legs; it writes nothing.
 */
final class OrderCost
{
    /**
     * ADR-111 addendum (2026-09-22, founder-requested): a single
     * "Cost Price" figure for Order Detail/CSV export to show — never
     * two competing cost columns (`cost_price` catalog snapshot vs
     * `real_cost_price_sen`), which reads as ambiguous to an accountant
     * auditing off this export (the documented source of truth for
     * order-level P&L). Reverse-engineers WHICH cost basis
     * `OrderFulfillmentService` actually used to arrive at the
     * currently-stored `platform_profit` (the real-cost-reconciliation
     * feature flag can be off, or the FX rate genuinely unavailable at
     * capture time, so `real_cost_price_sen` being non-null does NOT by
     * itself mean it was used) rather than guessing — the residual
     * formula is basis-agnostic (ADR-105 decision 8 / ADR-111 decision
     * 3), so checking which cost input satisfies it is exact, not a
     * heuristic. `Selling Price − Cost Price − Affiliate Profit` always
     * equals `Platform Profit` for whatever this returns.
     */
    public static function sen(Order $order): int
    {
        return self::reconcile($order)['cost'];
    }

    /**
     * 'real' — every cost figure that went into `platform_profit` was
     * the supplier's own real per-transaction price. 'mixed' — combo
     * only: some legs' real cost was known, at least one leg fell back
     * to its catalog `cost_price` (a genuinely unavailable FX rate at
     * that leg's own delivery moment, decision 6). 'estimated' — the
     * catalog snapshot was used, either because real-cost reconciliation
     * was off at delivery time, or this order hasn't delivered yet.
     */
    public static function basis(Order $order): string
    {
        return self::reconcile($order)['basis'];
    }

    /**
     * ADR-106 2026-11-02 addendum: what each delivered unit (the order, or
     * a combo leg) cost against what it was expected to cost at checkout,
     * placed on the attempt row that delivered it. Derived, never stored:
     * a unit is delivered once, its cost already has one home
     * (sen() / the leg's real cost) and its checkout cost
     * is its `initial` attempt row. A leg with no real cost reports
     * nothing, since its catalog cost at delivery is kept nowhere.
     *
     * @return list<array{attempt_id: int, order_delivery_leg_id: int|null, cost_vs_checkout_sen: int, cost_basis: string}>
     */
    public static function vsCheckout(Order $order): array
    {
        $attempts = $order->resendAttempts->sortBy('id');

        if ($order->deliveryLegs->isEmpty()) {
            $rows = $order->delivery_status === DeliveryStatus::Delivered
                ? [self::vsCheckoutRow($attempts->whereNull('order_delivery_leg_id'), null, self::sen($order), self::basis($order))]
                : [];
        } else {
            $rows = $order->deliveryLegs
                ->filter(fn (OrderDeliveryLeg $leg) => $leg->status === DeliveryStatus::Delivered && $leg->real_cost_price_sen !== null)
                ->map(fn (OrderDeliveryLeg $leg) => self::vsCheckoutRow($attempts->where('order_delivery_leg_id', $leg->id), $leg->id, $leg->real_cost_price_sen, 'real'))
                ->all();
        }

        return array_values(array_filter($rows));
    }

    /** @param  Collection<int, OrderResendAttempt>  $unitAttempts  one unit's attempts, oldest first */
    private static function vsCheckoutRow(Collection $unitAttempts, ?int $legId, int $costSen, string $basis): ?array
    {
        $checkout = $unitAttempts->firstWhere('attempt_type', 'initial');
        $delivering = $unitAttempts->where('outcome', 'success')->last();

        if ($checkout === null || $delivering === null) {
            return null;
        }

        return [
            'attempt_id' => $delivering->id,
            'order_delivery_leg_id' => $legId,
            'cost_vs_checkout_sen' => $costSen - $checkout->cost_price_sen,
            'cost_basis' => $basis,
        ];
    }

    /**
     * @return array{cost: int, basis: string}
     */
    private static function reconcile(Order $order): array
    {
        if ($order->deliveryLegs->isNotEmpty()) {
            return self::reconcileCombo($order);
        }

        if ($order->real_cost_price_sen !== null
            && $order->platform_profit === Order::residualProfit($order->selling_price, $order->real_cost_price_sen, $order->affiliate_profit)) {
            return ['cost' => $order->real_cost_price_sen, 'basis' => 'real'];
        }

        return ['cost' => $order->cost_price, 'basis' => 'estimated'];
    }

    /**
     * @return array{cost: int, basis: string}
     */
    private static function reconcileCombo(Order $order): array
    {
        // ADR-094 decision 35: a partial delivery's profit covers only the
        // delivered legs, out of what was kept after compensation.
        $partial = $order->delivery_status === DeliveryStatus::PartiallyDelivered;
        $legs = $partial ? $order->deliveryLegs->where('status', DeliveryStatus::Delivered) : $order->deliveryLegs;
        $revenue = $partial ? $order->selling_price - $order->compensationAmountSen() : $order->selling_price;
        $catalogTotal = (int) $legs->sum(fn (OrderDeliveryLeg $leg) => $leg->componentPackage?->cost_price ?? 0);
        $realTotal = (int) $legs->sum(fn (OrderDeliveryLeg $leg) => $leg->real_cost_price_sen ?? $leg->componentPackage?->cost_price ?? 0);
        $realLegs = $legs->filter(fn (OrderDeliveryLeg $leg) => $leg->real_cost_price_sen !== null)->count();

        // Item 63: classified by how many legs carry a real cost. With
        // none, the "real" total IS the catalog total — 'estimated'.
        if ($realLegs > 0 && $order->platform_profit === Order::residualProfit($revenue, $realTotal, $order->affiliate_profit)) {
            return ['cost' => $realTotal, 'basis' => $realLegs === $legs->count() ? 'real' : 'mixed'];
        }

        // §16 item 121: once realised, the profit was set from each leg's
        // catalog cost at delivery or settlement (ADR-107), which no column
        // keeps, so read it back from the profit rather than today's catalog.
        if ($order->isRealised()) {
            return ['cost' => $revenue - $order->platform_profit - $order->affiliate_profit, 'basis' => 'estimated'];
        }

        return ['cost' => $catalogTotal, 'basis' => 'estimated'];
    }
}
