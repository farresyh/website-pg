<?php

namespace App\Services\Report;

use App\Models\Affiliate;
use App\Models\Game;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Reseller;
use App\Services\Order\DeliveryStatus;
use App\Services\Pricing\PricingBasis;
use App\Services\Rebate\RebateLiability;
use Carbon\CarbonImmutable;

/**
 * Reports by day, game, product, payment method, partner, channel and
 * membership (definitions: `ReportService`), with the Compare of those that
 * have one.
 */
final class ReportBreakdowns
{
    public function __construct(private readonly ReportQuery $query) {}

    /**
     * Overview tab's Detailed Data Table. Only emits days that actually
     * had a paid order — unlike dailyTrend(), which zero-fills every day
     * in range (needed for a continuous chart line); doing that here too
     * for an unbounded/all-time range would be an unbounded row count.
     * Newest first, matching the reference layout.
     */
    public function dailyBreakdown(?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope): array
    {
        $dayExpr = $this->query->dayBucketExpr('paid_at');

        $sales = $this->query->scopedOrders($from, $toExclusive, $scope)
            ->selectRaw("{$dayExpr} as report_key, COALESCE(SUM(".Order::netSalesSql().'), 0) as sales, COUNT(*) as orders_count, COALESCE(SUM(transaction_fee), 0) as transaction_fees')
            ->groupBy('report_key')
            ->get()
            ->keyBy('report_key');

        $profitByDate = $this->query->profitByGroup($from, $toExclusive, $scope, $this->query->dayBucketExpr(LedgerEntry::orderProfitDateSql()));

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
        $sales = $this->query->salesByGroup($this->query->scopedOrders($from, $toExclusive, $scope), 'COALESCE(game_id, 0)');
        $profitByGame = $this->query->profitByGroup($from, $toExclusive, $scope, 'COALESCE(orders.game_id, 0)');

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
     * ADR-104 2026-10-15 — Compare for the Dashboard's Top games: each
     * listed game's sales against the same game's previous-range sales
     * (zero when it sold nothing then, so "new"). Keyed by game_id.
     */
    public function gameComparison(array $games, ?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope, bool $monthToDate): ?array
    {
        $current = array_column($games, 'sales', 'game_id');

        return ReportComparison::compareWith($from, $toExclusive, $monthToDate,
            fn ($prevFrom, $prevTo) => array_intersect_key(array_column($this->gameBreakdown($prevFrom, $prevTo, $scope), 'sales', 'game_id'), $current),
            fn (array $previous) => ReportComparison::changes($current, $previous + array_fill_keys(array_keys($current), 0), array_keys($current)),
        );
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
        $sales = $this->query->salesByGroup($this->query->scopedOrders($from, $toExclusive, $scope), $groupExpr);
        $profit = $this->query->profitByGroup($from, $toExclusive, $scope, $groupExpr);
        $names = $this->query->scopedOrders($from, $toExclusive, $scope)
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
        $groups = $this->query->scopedOrders($from, $toExclusive, $scope)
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
        $sales = $this->query->salesByGroup($this->query->scopedOrders($from, $toExclusive, $scope)->whereNull('wallet_reseller_id'), 'COALESCE(affiliate_id, 0)');
        $profitByAffiliate = $this->query->profitByGroup($from, $toExclusive, $scope, 'COALESCE(orders.affiliate_id, 0)', storefrontOnly: true);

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
        $sales = $this->query->salesByGroup($this->query->scopedOrders($from, $toExclusive, $scope), 'COALESCE(wallet_reseller_id, 0)');
        $profitByReseller = $this->query->profitByGroup($from, $toExclusive, $scope, 'COALESCE(orders.wallet_reseller_id, 0)');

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
     * door (API, bot or portal).
     */
    public function channelBreakdown(?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope): array
    {
        $channelExpr = fn (string $t) => "CASE WHEN {$t}.wallet_reseller_id IS NOT NULL THEN 'reseller_wallet'"
            ." WHEN (SELECT a.is_owned FROM affiliates a WHERE a.id = {$t}.affiliate_id) = 1 THEN 'own_brand'"
            ." ELSE 'external_affiliate' END";

        $sales = $this->query->salesByGroup($this->query->scopedOrders($from, $toExclusive, $scope), $channelExpr('orders'));
        $profit = $this->query->profitByGroup($from, $toExclusive, $scope, $channelExpr('orders'));

        $channels = array_map(fn (string $channel) => [
            'channel' => $channel,
            'sales' => (int) ($sales->get($channel)->sales ?? 0),
            'orders_count' => (int) ($sales->get($channel)->orders_count ?? 0),
            'platform_profit' => $profit->get($channel)['platform'] ?? 0,
            'affiliate_profit' => $profit->get($channel)['affiliate'] ?? 0,
            // ADR-139 decision 24: only the wallet channel has a rebate.
            'reseller_rebates' => $channel === 'reseller_wallet' ? $this->resellerRebates($from, $toExclusive, $scope) : null,
        ], ['own_brand', 'reseller_wallet', 'external_affiliate']);

        $byPlacedVia = $this->query->salesByGroup(
            $this->query->scopedOrders($from, $toExclusive, $scope)->whereNotNull('wallet_reseller_id'),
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

    /** R13 Phase 1 — Compare for the Partners tab's channel cards: each channel's sales. */
    public function channelComparison(array $current, ?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope, bool $monthToDate): ?array
    {
        $salesByChannel = fn (array $breakdown) => array_column($breakdown['channels'], 'sales', 'channel');

        return ReportComparison::compareWith($from, $toExclusive, $monthToDate,
            fn ($prevFrom, $prevTo) => $this->channelBreakdown($prevFrom, $prevTo, $scope),
            fn (array $previous) => ReportComparison::changes($salesByChannel($current), $salesByChannel($previous), array_keys($salesByChannel($current))),
        );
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
        [$from, $toExclusive] = ReportQuery::boundedRange($from, $toExclusive);

        return app(RebateLiability::class)->reductionSen($from, $toExclusive);
    }

    /**
     * ADR-104 2026-10-08 addendum R5 — delivery outcomes per game among
     * paid orders, the per-game version of `orderStatusFunnel()`. Most
     * orders first.
     */
    public function deliveryByGame(?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope): array
    {
        $rows = $this->query->scopedOrders($from, $toExclusive, $scope)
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
        $totals = $this->query->scopedOrders($from, $toExclusive, $scope)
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
     * R13 Phase 1 — Compare for the Membership tab's KPI cards: the same
     * breakdown over the previous range, through the same seam as the summary.
     */
    public function membershipComparison(array $current, ?CarbonImmutable $from, ?CarbonImmutable $toExclusive, ReportScope $scope, bool $monthToDate): ?array
    {
        return ReportComparison::compareWith($from, $toExclusive, $monthToDate,
            fn ($prevFrom, $prevTo) => $this->membershipBreakdown($prevFrom, $prevTo, $scope),
            fn (array $previous) => ReportComparison::changes($current, $previous, array_keys($current)),
        );
    }
}
