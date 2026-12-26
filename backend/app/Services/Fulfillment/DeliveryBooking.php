<?php

namespace App\Services\Fulfillment;

use App\Models\Order;
use App\Models\Supplier;
use App\Services\Campaign\CampaignService;
use App\Services\Currency\LandedCostRate;
use App\Services\Ledger\LedgerService;
use App\Services\NightMarket\NightMarketCardService;
use App\Services\Notification\CustomerNotificationService;
use App\Services\Order\DeliveryStatus;
use App\Services\Voucher\VoucherService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What a delivery is worth and what it books: the real cost, the profit left
 * after it (ADR-111), and, once delivered, the ledger credit and the voucher,
 * promo and Night Market card made permanent. Every path into Delivered goes
 * through book(), under the caller's order lock and in its transaction.
 *
 * The supplier's drawdown is not here: it is recorded after that transaction
 * commits (ADR-083 decision 3), by whoever made the call.
 */
final class DeliveryBooking
{
    public function __construct(
        private readonly LandedCostRate $landedCost,
        private readonly LedgerService $ledger,
        private readonly VoucherService $vouchers,
        private readonly CampaignService $campaigns,
        private readonly NightMarketCardService $nightMarketCards,
    ) {}

    /**
     * ADR-111 decision 2/6, ADR-134 decisions 5–6: converts the supplier's
     * own real per-transaction price (`$resultData['price']`, when present)
     * into MYR sen at the supplier's landed cost rate — what its deposit
     * cost — rounded like the pool, so this order's cost is the cost its
     * drawdown gets in COGS. Returns null — never throws, never blocks
     * delivery — when no price was reported or the supplier has no
     * deposit; the caller then keeps the checkout cost for this delivery.
     */
    public function realCostSen(?array $resultData, Supplier $supplier): ?int
    {
        if (! isset($resultData['price'])) {
            return null;
        }

        $sen = $this->landedCost->toCostSen($supplier, (float) $resultData['price']);

        if ($sen === null) {
            // A foreign supplier with no recorded deposit can't be priced (ADR-134 decision 4); the order keeps its checkout cost.
            Log::warning('Real-cost reconciliation: no landed cost rate for this supplier, falling back to catalog cost for this delivery', [
                'supplier_id' => $supplier->id,
            ]);
        }

        return $sen;
    }

    /**
     * The columns of a single order that turns Delivered, whoever confirmed it:
     * the supplier's own answer, a webhook or poll, or an admin. With no real
     * cost the profit keeps its checkout estimate.
     *
     * @return array<string, mixed>
     */
    public function deliveredColumns(Order $locked, DeliveryStatus $status, string|int|null $supplierRef, mixed $supplierResponse, ?int $realCostPriceSen): array
    {
        $columns = [
            'supplier_ref' => $supplierRef,
            'supplier_response' => $supplierResponse,
            'delivery_status' => $status->value,
            'delivered_at' => now(),
            'real_cost_price_sen' => $realCostPriceSen,
        ];

        return $realCostPriceSen === null ? $columns : $columns + $this->reconcileProfit($locked, $realCostPriceSen);
    }

    /**
     * ADR-111 decision 3: the one basis-agnostic residual formula,
     * `platform_profit = selling_price (frozen) − real_cost − affiliate_profit`
     * — the same identity ADR-105 decision 8 established, now fed by
     * the real per-transaction cost instead of a catalog snapshot.
     * `affiliate_profit` is never touched: whatever checkout or
     * `OrderResendService::resend()`'s own per-basis formula already
     * determined for it stays exactly as-is (decision 3's own text) —
     * only `platform_profit` absorbs the gap between what was assumed
     * and what was actually paid. Returns the fields to merge into the
     * caller's own `update()` call, never writes directly, so this
     * stays a plain calculation the caller applies alongside whatever
     * else that same call is already updating (decision 2's "no extra
     * query, no extra transaction").
     *
     * @return array{platform_profit: int, profit_reconciled_flagged: bool, cost_rate: string}
     */
    private function reconcileProfit(Order $locked, int $realCostPriceSen): array
    {
        $reconciledProfit = Order::residualProfit($locked->selling_price, $realCostPriceSen, $locked->affiliate_profit);
        $flagged = $this->isDriftFlagged($locked->platform_profit, $reconciledProfit, $locked->selling_price);

        if ($flagged) {
            Log::warning('Real-cost profit reconciliation flagged this delivery', [
                'order_id' => $locked->id,
                'estimated_platform_profit' => $locked->platform_profit,
                'reconciled_platform_profit' => $reconciledProfit,
                'real_cost_price_sen' => $realCostPriceSen,
            ]);
        }

        return [
            'platform_profit' => $reconciledProfit,
            'profit_reconciled_flagged' => $flagged,
            // The profit now rests on a landed cost, whatever the checkout estimate was (ADR-134 decision 13).
            'cost_rate' => Order::COST_RATE_LANDED,
        ];
    }

    /**
     * ADR-111 decision 7: the universal visibility signal — fires on any
     * negative reconciled profit (unconditionally), OR a material drift
     * from the pre-reconciliation estimate that's BOTH more than RM1
     * (100 sen) AND more than 1% of `selling_price` (a flat sen
     * threshold alone under-protects a large order; a percentage alone
     * over-fires on a small, normally-volatile one). Starting numbers,
     * not empirically tuned — revisit once real resend/combo volume at
     * varied order sizes exists (ADR-111's own Consequence-to-track).
     */
    public function isDriftFlagged(int $previousEstimatedProfit, int $reconciledProfit, int $sellingPrice): bool
    {
        if ($reconciledProfit < 0) {
            return true;
        }

        $driftSen = abs($reconciledProfit - $previousEstimatedProfit);

        return $driftSen > 100 && $driftSen > (int) round($sellingPrice * 0.01);
    }

    /**
     * Both payment and delivery succeeded: the profit is credited and every
     * reserved instrument is spent for good. Not repeatable; the caller's
     * status guard is what lets it run once.
     */
    public function book(Order $locked): void
    {
        $this->creditProfit($locked);
        $this->commitInstruments($locked->id);
    }

    /**
     * Every delivered order writes exactly two order_profit credit
     * entries (PRD §8 LedgerEntry) — kept as two rows even though MVP
     * has only the single internal owner-affiliate, so this never needs
     * to change when Phase 2 onboards real third-party affiliates.
     *
     * ADR-018 decision #6: the single, explicit guard that keeps a
     * sandbox order from ever reaching the real ledger — chosen over a
     * parallel "sandbox fulfillment service" so every other line above
     * this method stays 100% shared and unduplicated between real and
     * test orders.
     */
    private function creditProfit(Order $order): void
    {
        if ($order->is_test) {
            return;
        }

        $this->ledger->creditOrderProfit($order);

        // ADR-116 decision 4: every path into Delivered runs through here,
        // so this is the one receipt trigger. After commit (never message
        // for a rolled-back delivery), and never allowed to fail the delivery.
        $orderId = $order->id;
        DB::afterCommit(function () use ($orderId) {
            try {
                app(CustomerNotificationService::class)->orderDelivered($orderId);
            } catch (Throwable $e) {
                Log::warning('Delivered receipt not queued', ['order_id' => $orderId, 'exception' => $e->getMessage()]);
            }
        });
    }

    /**
     * ADR-024 decision 6 + ADR-118 V9 + ADR-141 decision 15: both payment and
     * delivery succeeded, so any reserved voucher, promo redemption or Night
     * Market card on the order is now
     * permanent. No-op for an order that used none of them.
     */
    private function commitInstruments(int $orderId): void
    {
        $this->vouchers->commit($orderId);
        $this->campaigns->commit($orderId);
        $this->nightMarketCards->commit($orderId);
    }
}
