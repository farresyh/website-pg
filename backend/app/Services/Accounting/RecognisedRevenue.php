<?php

namespace App\Services\Accounting;

use App\Models\Order;
use App\Models\PromoCode;
use App\Services\Order\DeliveryStatus;
use App\Support\Keyset;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\LazyCollection;

/**
 * ADR-083 decision 8 + ADR-094 decision 41, extracted by ADR-104's
 * 2026-10-08 addendum R7 so the Monthly Summary's "Sales revenue" and
 * the Reports Bridge to Accounting read one definition and cannot drift.
 *
 * Revenue is recognised on delivery, filed by `recognised_at` (ADR-127
 * decision 1; it was `paid_at`, which put an order paid in one month and
 * delivered in the next into neither month's lines): Σ `selling_price`
 * of delivered orders, plus each settled partial order's `selling_price`
 * net of its compensation. It deliberately does not
 * filter `payment_status` (the original definition); the Bridge's
 * "Unexplained difference" row is what surfaces a delivered order that
 * was never paid. Null bounds mean all time.
 */
final class RecognisedRevenue
{
    /** What a recognised order is costed and split by; never `supplier_response`, the bulk of a row. */
    private const COLUMNS = [
        'id', 'order_number', 'recognised_at', 'delivery_status', 'payment_status', 'selling_price', 'promo_discount_sen', 'cost_price', 'real_cost_price_sen',
        'platform_profit', 'affiliate_profit', 'wallet_reseller_id', 'promo_code_id', 'attributed_promo_code_id', 'game_id', 'package_id', 'player_id',
    ];

    /** What compensationAmountSen() reads. */
    private const COMPENSATION = ['voucher', 'voucherRedemption', 'walletRefunds'];

    public function revenueSen(?CarbonInterface $from, ?CarbonInterface $toExclusive): int
    {
        return (int) $this->inRange(Order::query(), $from, $toExclusive)
            ->where('delivery_status', DeliveryStatus::Delivered->value)
            ->sum('selling_price')
            + (int) $this->settledPartialOrders($from, $toExclusive)->sum(fn (Order $o) => $this->keptSen($o));
    }

    /** Every order whose revenue is recognised in the range, as a query: delivered, or a partial delivery that was settled. */
    public function recognised(?CarbonInterface $from, ?CarbonInterface $toExclusive): Builder
    {
        return $this->inRange(Order::query(), $from, $toExclusive)->realised();
    }

    /**
     * The same orders one at a time, oldest recognised first: the set the
     * Monthly Summary's COGS is costed over (ADR-083 2026-10-17 addendum),
     * so cost always follows revenue.
     *
     * @return LazyCollection<int, Order>
     */
    public function recognisedOrders(?CarbonInterface $from, ?CarbonInterface $toExclusive): LazyCollection
    {
        return Keyset::lazy($this->recognised($from, $toExclusive)->select(self::COLUMNS), 'recognised_at', function (Collection $batch) {
            $batch->load('deliveryLegs.componentPackage:id,cost_price');
            $batch->where('delivery_status', DeliveryStatus::PartiallyDelivered)->load(self::COMPENSATION);
        });
    }

    /**
     * ADR-118 V13: the promo discount given on the revenue recognised in
     * the range (gross = net + this). A settled partial order counts only the
     * share it kept, rounded down, beside keptSen().
     */
    public function promoDiscountSen(?CarbonInterface $from, ?CarbonInterface $toExclusive): int
    {
        return (int) $this->inRange(Order::query(), $from, $toExclusive)
            ->where('delivery_status', DeliveryStatus::Delivered->value)
            ->sum('promo_discount_sen')
            + (int) $this->settledPartialOrders($from, $toExclusive)->sum(fn (Order $o) => $this->keptPromoSen($o));
    }

    /**
     * ADR-118 V14: promoDiscountSen() per code, for the campaign scorecard.
     *
     * @return array<int, int> promo_code_id => sen
     */
    public function promoDiscountByCode(?CarbonInterface $from, ?CarbonInterface $toExclusive): array
    {
        $byCode = $this->inRange(Order::query(), $from, $toExclusive)
            ->where('delivery_status', DeliveryStatus::Delivered->value)
            ->whereNotNull('promo_code_id')
            ->groupBy('promo_code_id')
            ->selectRaw('promo_code_id, SUM(promo_discount_sen) as total')
            ->pluck('total', 'promo_code_id')
            ->map(fn ($sen) => (int) $sen)
            ->all();

        foreach ($this->settledPartialOrders($from, $toExclusive, fn (Builder $q) => $q->whereNotNull('promo_code_id')) as $order) {
            $byCode[$order->promo_code_id] = ($byCode[$order->promo_code_id] ?? 0) + $this->keptPromoSen($order);
        }

        return $byCode;
    }

    public function keptPromoSen(Order $order): int
    {
        return $order->selling_price > 0 ? intdiv($order->promo_discount_sen * $this->keptSen($order), $order->selling_price) : 0;
    }

    /** What a settled partial order kept: the revenue it is recognised at. */
    public function keptSen(Order $order): int
    {
        return $order->selling_price - $order->compensationAmountSen();
    }

    /**
     * A partially delivered order is recognised once settled (like a
     * Failed one, it has no final economics before). Read rather than
     * expressed in SQL, since what it kept comes from its compensation.
     *
     * @param  ?Closure(Builder): mixed  $only  narrows the orders read
     * @return LazyCollection<int, Order>
     */
    public function settledPartialOrders(?CarbonInterface $from, ?CarbonInterface $toExclusive, ?Closure $only = null): LazyCollection
    {
        $query = $this->inRange(Order::query(), $from, $toExclusive)
            ->where('delivery_status', DeliveryStatus::PartiallyDelivered->value)
            ->compensated()
            ->select(self::COLUMNS)
            ->when($only, fn (Builder $q) => $q->tap($only));

        return Keyset::lazy($query, 'recognised_at', fn (Collection $batch) => $batch->load(self::COMPENSATION));
    }

    /**
     * ADR-139 decision 5: one reseller's recognised wallet sales and platform
     * profit in the range — the rebate's reach and cap read the same set the
     * Monthly Summary recognises, never a second definition.
     *
     * @return array{sales_sen: int, profit_sen: int}
     */
    public function walletResellerTotals(int $resellerId, ?CarbonInterface $from, ?CarbonInterface $toExclusive): array
    {
        $delivered = $this->inRange(Order::query(), $from, $toExclusive)
            ->where('wallet_reseller_id', $resellerId)
            ->where('delivery_status', DeliveryStatus::Delivered->value)
            ->selectRaw('COALESCE(SUM(selling_price), 0) AS sales, COALESCE(SUM(platform_profit), 0) AS profit')
            ->first();
        $sales = (int) $delivered->sales;
        $profit = (int) $delivered->profit;
        foreach ($this->settledPartialOrders($from, $toExclusive, fn (Builder $q) => $q->where('wallet_reseller_id', $resellerId)) as $order) {
            $sales += $this->keptSen($order);
            $profit += $order->platform_profit;
        }

        return ['sales_sen' => $sales, 'profit_sen' => $profit];
    }

    /**
     * ADR-118 V27: every order attributed to a KOL code whose revenue is
     * recognised in the range, with the sales it is recognised at (a
     * settled partial's kept amount) and its platform profit — the base of
     * a campaign's revenue share, its profit limit and its statement lines.
     * One definition for all three; the scorecard's paid-date sales are not it.
     *
     * @return LazyCollection<int, array{campaign_id: int, order: Order, sales_sen: int, profit_sen: int}>
     */
    public function attributedSales(?CarbonInterface $from, ?CarbonInterface $toExclusive, ?int $campaignId = null): LazyCollection
    {
        $campaignOf = PromoCode::query()->when($campaignId, fn (Builder $q) => $q->where('campaign_id', $campaignId))->pluck('campaign_id', 'id');
        $query = $this->recognised($from, $toExclusive)
            ->whereNotNull('attributed_promo_code_id')
            ->when($campaignId, fn (Builder $q) => $q->whereIn('attributed_promo_code_id', $campaignOf->keys()))
            ->select(self::COLUMNS);

        return Keyset::lazy($query, 'recognised_at', function (Collection $batch) {
            $batch->load(['game:id,name', 'package:id,name', 'voucherRedemption.voucher']);
            $batch->where('delivery_status', DeliveryStatus::PartiallyDelivered)->loadMissing(self::COMPENSATION);
        })->map(fn (Order $order) => [
            'campaign_id' => (int) $campaignOf[$order->attributed_promo_code_id],
            'order' => $order,
            // ADR-153 decision 11: what a marketing voucher paid is not the KOL's sales.
            'sales_sen' => max(0, ($order->delivery_status === DeliveryStatus::Delivered ? (int) $order->selling_price : $this->keptSen($order)) - $order->marketingVoucherPaidSen()),
            'profit_sen' => (int) $order->platform_profit,
        ]);
    }

    private function inRange(Builder $query, ?CarbonInterface $from, ?CarbonInterface $toExclusive): Builder
    {
        return $query
            ->where('is_test', false)
            ->whereNotNull('recognised_at')
            ->when($from, fn (Builder $q) => $q->where('recognised_at', '>=', $from))
            ->when($toExclusive, fn (Builder $q) => $q->where('recognised_at', '<', $toExclusive));
    }
}
