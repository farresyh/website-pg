<?php

namespace App\Services\Accounting;

use App\Models\Order;
use App\Models\OrderDeliveryLeg;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Models\SupplierTransfer;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\OrderCost;
use App\Support\MalaysiaTime;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * ADR-083 2026-10-17 addendum (§16 item 115): the month's cost of sales at
 * funded cost. A prepaid supplier deposit can't be withdrawn, so it is a
 * non-monetary prepayment (IFRIC 22): what an order cost is its drawdown
 * at the MYR paid per unit of deposit, not the market rate at delivery
 * that `OrderCost::sen()` uses.
 *
 * Costed per "unit": a plain order, or each delivered leg of a combo (a
 * leg draws down on its own, ADR-094 decision 11). A unit with drawdowns
 * from a supplier we can value is funded; any other unit falls back to
 * its own cost, so a cost is never dropped.
 */
final class FundedCostOfSales
{
    /**
     * A unit's cost is its drawdowns net of any supplier refund of them (a
     * late failure reopened, ADR-102 2026-12-01 addendum), so a reopened then
     * resent order costs only the charge that delivered it.
     */
    private const UNIT_COST_TYPES = [SupplierLedgerEntryType::OrderDrawdown->value, SupplierLedgerEntryType::Refund->value];

    /** @var ?array<int, ?MovingAveragePool> supplier_id => its pool, only inside sharingPools() */
    private ?array $pools = null;

    public function __construct(private readonly RecognisedRevenue $revenue = new RecognisedRevenue) {}

    /**
     * Replays each supplier's pool once for everything `$work` values. A
     * replay reads every drawdown since the pool opened, and a close values
     * each earlier month. Only for work that writes no supplier row.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function sharingPools(Closure $work): mixed
    {
        if ($this->pools !== null) {
            return $work();
        }
        $this->pools = [];
        try {
            return $work();
        } finally {
            $this->pools = null;
        }
    }

    /** A prepaid supplier's pool as it stands now; null for any other supplier. */
    public function pool(int $supplierId): ?MovingAveragePool
    {
        if ($this->pools !== null && array_key_exists($supplierId, $this->pools)) {
            return $this->pools[$supplierId];
        }
        $pool = Supplier::query()->whereKey($supplierId)->pooled()->exists() ? MovingAveragePool::replay($supplierId, $this) : null;
        if ($this->pools !== null) {
            $this->pools[$supplierId] = $pool;
        }

        return $pool;
    }

    /**
     * @return array{cogs_sen: int, cogs_at_order_cost_sen: int, cogs_funding_difference_sen: int, cogs_fallback_order_count: int, drawdowns_not_in_cogs_sen: int}
     */
    public function forPeriod(Carbon $from, Carbon $toExclusive): array
    {
        $lastDay = $toExclusive->copy()->setTimezone(MalaysiaTime::TIMEZONE)->subDay()->toDateString();
        $valuer = $this->valuer($lastDay);
        $fallbackSen = 0;
        $fallbackOrders = 0;
        $atOrderCost = 0;

        // One batch of orders at a time: a month's orders never sit in memory together (2026-12-29 addendum, decision 12).
        foreach ($this->revenue->recognisedOrders($from, $toExclusive)->chunk(1000) as $orders) {
            $drawdowns = $this->drawdownsFor(
                $orders->filter(fn (Order $o) => $o->deliveryLegs->isEmpty())->pluck('id')->all(),
                $orders->flatMap(fn (Order $o) => self::deliveredLegs($o)->pluck('id'))->all(),
            );

            foreach ($orders as $order) {
                $atOrderCost += OrderCost::sen($order);
                $fellBack = false;
                /** @var array<string, Order|OrderDeliveryLeg> $units  "order:7" / "order_delivery_leg:12" => model */
                $units = $order->deliveryLegs->isEmpty() ? ["order:{$order->id}" => $order] : self::deliveredLegs($order)->keyBy(fn (OrderDeliveryLeg $leg) => "order_delivery_leg:{$leg->id}")->all();
                foreach ($units as $key => $unit) {
                    $rows = $drawdowns->get($key, collect());

                    if ($rows->isNotEmpty() && $rows->every(fn ($row) => $valuer->canValue($row))) {
                        $rows->each(fn ($row) => $valuer->add($row));

                        continue;
                    }

                    $fallbackSen += $unit instanceof Order
                        ? OrderCost::sen($unit)
                        : (int) ($unit->real_cost_price_sen ?? $unit->componentPackage?->cost_price ?? 0);
                    $fellBack = true;
                }
                $fallbackOrders += (int) $fellBack;
            }
        }

        $cogs = -$valuer->sen() + $fallbackSen;

        return [
            'cogs_sen' => $cogs,
            'cogs_at_order_cost_sen' => $atOrderCost,
            'cogs_funding_difference_sen' => $cogs - $atOrderCost,
            'cogs_fallback_order_count' => $fallbackOrders,
            'drawdowns_not_in_cogs_sen' => $this->drawdownsNotInCogs($from, $toExclusive, $valuer),
        ];
    }

    /**
     * MYR per unit of foreign currency, weighted by each transfer's own
     * net foreign amount received — `Σ amount_myr_sent / Σ net_foreign_received`
     * across every non-voided transfer for this supplier sent on or before
     * `$asOfDate` (a KL date). Also the month close's supplier prepaid
     * figure (2026-10-10 addendum, decision 13). Cumulative over all
     * transfers: the 2026-10-17 addendum's known limit H1, so from
     * `MovingAveragePool::OPENS_ON` a foreign-currency supplier is costed by
     * `MovingAveragePool` instead (2026-10-25 addendum), and this rate is
     * used only up to the day before.
     *
     * An MYR supplier is always 1.0 (ADR-125 2026-10-18 addendum, decision
     * 30): its unit is a ringgit, with or without transfers, and whether a
     * transfer fee belongs in unit cost waits for the accountant (PRD §16
     * item 81). Every caller — COGS, supplier corrections, the month-end
     * prepaid/payable — gets the same answer from here.
     */
    public function weightedAverageRate(int $supplierId, string $asOfDate): ?float
    {
        if (Supplier::query()->whereKey($supplierId)->value('currency') === 'MYR') {
            return 1.0;
        }

        $transfers = SupplierTransfer::query()
            ->where('supplier_id', $supplierId)
            ->whereNull('voided_at')
            ->where('transferred_on', '<=', $asOfDate)
            ->get(['amount_myr_sent', 'amount_foreign_received', 'supplier_fee']);

        $totalMyrSen = $transfers->sum('amount_myr_sent');
        $totalForeign = $transfers->sum(fn (SupplierTransfer $t) => (float) $t->netForeignReceived());

        if ($totalForeign <= 0.0) {
            return null;
        }

        return ($totalMyrSen / 100) / $totalForeign;
    }

    /**
     * Drawdowns recorded this month whose unit is not in this month's
     * COGS: an unsettled partial combo, an order recognised in another
     * month, or a row tied to no recognised order. Shown so a drawdown
     * can't leave the books unseen.
     */
    private function drawdownsNotInCogs(Carbon $from, Carbon $toExclusive, SupplierRowValuer $valuer): int
    {
        // ponytail: an IDR supplier with no transfer yet has no rate, so its rows here value at 0; its recognised orders still fall back to their own cost.
        $rows = SupplierLedgerEntry::query()
            ->whereIn('type', self::UNIT_COST_TYPES)
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $toExclusive)
            ->select(['id', 'supplier_id', 'amount', 'created_at', 'reference_type', 'reference_id'])
            ->lazyById();

        foreach ($rows->chunk(1000) as $batch) {
            $ids = fn (string $type) => $batch->where('reference_type', $type)->pluck('reference_id');
            $orders = $this->revenue->recognised($from, $toExclusive);
            $recognised = [
                'order' => (clone $orders)->whereIntegerInRaw('id', $ids('order'))->doesntHave('deliveryLegs')->pluck('id')->flip(),
                'order_delivery_leg' => OrderDeliveryLeg::query()->whereIntegerInRaw('id', $ids('order_delivery_leg'))
                    ->where('status', DeliveryStatus::Delivered->value)->whereIn('order_id', $orders->select('id'))->pluck('id')->flip(),
            ];
            $batch->reject(fn ($row) => isset($recognised[$row->reference_type][$row->reference_id]))->each(fn ($row) => $valuer->add($row));
        }

        return -$valuer->sen();
    }

    /** @return Collection<int, OrderDeliveryLeg> */
    private static function deliveredLegs(Order $order): Collection
    {
        return $order->deliveryLegs->where('status', DeliveryStatus::Delivered);
    }

    /**
     * @param  list<int>  $orderIds
     * @param  list<int>  $legIds
     * @return Collection<string, Collection<int, SupplierLedgerEntry>> by "reference_type:reference_id"
     */
    private function drawdownsFor(array $orderIds, array $legIds): Collection
    {
        return SupplierLedgerEntry::query()
            ->whereIn('type', self::UNIT_COST_TYPES)
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('reference_type', 'order')->whereIntegerInRaw('reference_id', $orderIds))
                ->orWhere(fn ($q) => $q->where('reference_type', 'order_delivery_leg')->whereIntegerInRaw('reference_id', $legIds)))
            ->get(['id', 'supplier_id', 'amount', 'created_at', 'reference_type', 'reference_id'])
            ->groupBy(fn ($row) => "{$row->reference_type}:{$row->reference_id}");
    }

    /**
     * What supplier ledger rows cost in sen, signed like their amounts (a
     * drawdown is negative). The month close's supplier corrections line
     * values its rows here too, so every reader costs a row the same way:
     * up to the day before the pool opens at the cumulative average, from it
     * at the pool (2026-10-25 addendum), for every prepaid supplier (ADR-134
     * decision 3).
     */
    public function valuer(string $lastDay): SupplierRowValuer
    {
        return new SupplierRowValuer($this, min($lastDay, MovingAveragePool::OPENING_DAY));
    }
}
