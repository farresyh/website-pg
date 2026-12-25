<?php

namespace Tests\Feature\Services\Report;

use App\Models\Affiliate;
use App\Models\Game;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Reseller;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\PaymentStatus;
use App\Services\Report\ReportBreakdowns;
use App\Services\Report\ReportScope;
use App\Services\Report\ReportService;
use App\Support\MalaysiaTime;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Locks in the definitions grilled/pinned 2026-08-26 (see
 * ReportService's own doc comment) — these are the exact behaviors a
 * regression here would silently produce wrong business numbers for.
 */
class ReportServiceTest extends TestCase
{
    use RefreshDatabase;

    private ReportService $reports;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reports = app(ReportService::class);
    }

    /** ADR-086 filter-unification follow-up — dailyTrend() now takes an explicit range, no more "last N days" built in. */
    private function lastNDaysRange(int $days): array
    {
        $todayKl = CarbonImmutable::now(MalaysiaTime::TIMEZONE)->startOfDay();

        return [$todayKl->subDays($days - 1)->setTimezone('UTC'), $todayKl->addDay()->setTimezone('UTC')];
    }

    /** A Delivered order here was recognised when it was paid (ADR-127). */
    private function order(array $overrides = []): Order
    {
        $attributes = array_merge(['placed_via' => 'storefront',
            'affiliate_id' => $this->primaryAffiliate()->id,
            'order_number' => 'KRS-'.uniqid(),
            'customer_email' => 'buyer@example.com',
            'player_id' => '123456',
            'cost_price' => 900,
            'standard_selling_price' => 900,
            'selling_price' => 1000,
            'transaction_fee' => 100,
            'final_amount' => 1100,
            'platform_profit' => 100,
            'affiliate_profit' => 20,
            'payment_status' => PaymentStatus::Paid->value,
            'paid_at' => now(),
            'delivery_status' => DeliveryStatus::Delivered->value,
            'is_test' => false,
        ], $overrides);
        $attributes['recognised_at'] ??= $attributes['delivery_status'] === DeliveryStatus::Delivered->value ? $attributes['paid_at'] : null;

        return Order::query()->create($attributes);
    }

    public function test_summary_only_counts_paid_orders(): void
    {
        $this->order(); // Paid
        $this->order(['payment_status' => PaymentStatus::Pending->value, 'paid_at' => null, 'final_amount' => 5000]);

        $summary = $this->reports->summary(null, null, ReportScope::all());

        $this->assertSame(1, $summary['orders_count']);
        $this->assertSame(1100, $summary['total_sales']);
    }

    public function test_summary_excludes_test_orders(): void
    {
        $this->order();
        $this->order(['is_test' => true, 'final_amount' => 99999]);

        $summary = $this->reports->summary(null, null, ReportScope::all());

        $this->assertSame(1, $summary['orders_count']);
        $this->assertSame(1100, $summary['total_sales']);
    }

    public function test_profit_is_ledger_sourced_not_the_cached_column(): void
    {
        $delivered = $this->order(['platform_profit' => 100, 'affiliate_profit' => 20]);
        (new LedgerService)->credit('platform', null, $delivered->platform_profit, 'order_profit', 'order', $delivered->id);
        (new LedgerService)->credit('affiliate', null, $delivered->affiliate_profit, 'order_profit', 'order', $delivered->id);

        // Paid, but delivery failed and never became a ledger-recognized
        // profit — Order.platform_profit is still nonzero (stamped at
        // checkout), but must NOT count here.
        $this->order([
            'platform_profit' => 500,
            'affiliate_profit' => 80,
            'delivery_status' => DeliveryStatus::Failed->value,
        ]);

        $summary = $this->reports->summary(null, null, ReportScope::all());

        $this->assertSame(100, $summary['platform_profit']);
        $this->assertSame(20, $summary['affiliate_profit']);
        $this->assertSame(2, $summary['orders_count']); // both still count as "orders"/"sales"
        $this->assertSame(2200, $summary['total_sales']);
    }

    public function test_margin_pct_uses_platform_profit_over_sales(): void
    {
        $order = $this->order(['final_amount' => 1000, 'platform_profit' => 100]);
        (new LedgerService)->credit('platform', null, 100, 'order_profit', 'order', $order->id);

        $summary = $this->reports->summary(null, null, ReportScope::all());

        $this->assertSame(10.0, $summary['margin_pct']);
    }

    public function test_affiliate_filter_scopes_sales_and_keeps_profits_separate(): void
    {
        $affiliateA = Affiliate::query()->create(['business_name' => 'Affiliate A', 'markup_pct' => 5]);
        $affiliateB = Affiliate::query()->create(['business_name' => 'Affiliate B', 'markup_pct' => 5]);

        $orderA = $this->order(['affiliate_id' => $affiliateA->id, 'final_amount' => 1000, 'platform_profit' => 50, 'affiliate_profit' => 30]);
        (new LedgerService)->credit('platform', null, 50, 'order_profit', 'order', $orderA->id);
        (new LedgerService)->credit('affiliate', $affiliateA->id, 30, 'order_profit', 'order', $orderA->id);

        $orderB = $this->order(['affiliate_id' => $affiliateB->id, 'final_amount' => 2000, 'platform_profit' => 90, 'affiliate_profit' => 60]);
        (new LedgerService)->credit('platform', null, 90, 'order_profit', 'order', $orderB->id);
        (new LedgerService)->credit('affiliate', $affiliateB->id, 60, 'order_profit', 'order', $orderB->id);

        $summaryAll = $this->reports->summary(null, null, ReportScope::all());
        $summaryA = $this->reports->summary(null, null, new ReportScope(affiliateId: $affiliateA->id));

        $this->assertSame(3000, $summaryAll['total_sales']);
        $this->assertSame(140, $summaryAll['platform_profit']);
        $this->assertSame(90, $summaryAll['affiliate_profit']);

        $this->assertSame(1000, $summaryA['total_sales']);
        $this->assertSame(50, $summaryA['platform_profit']);
        $this->assertSame(30, $summaryA['affiliate_profit']);
    }

    public function test_latest_order_is_most_recent_paid_by_paid_at(): void
    {
        $this->order(['order_number' => 'OLDER', 'paid_at' => now()->subDay()]);
        $newer = $this->order(['order_number' => 'NEWER', 'paid_at' => now()]);
        $this->order(['order_number' => 'PENDING-NEWEST', 'payment_status' => PaymentStatus::Pending->value, 'paid_at' => null]);

        $summary = $this->reports->summary(null, null, ReportScope::all());

        $this->assertSame('NEWER', $summary['latest_order']['order_number']);
        // ADR-104 R5 — the page links straight to the order (`/admin/orders?order={id}`).
        $this->assertSame($newer->id, $summary['latest_order']['id']);
    }

    public function test_daily_trend_attributes_todays_late_night_order_to_today_kl(): void
    {
        $todayKl = CarbonImmutable::now(MalaysiaTime::TIMEZONE)->startOfDay();
        $lateNight = $todayKl->addHours(23)->addMinutes(30);

        $this->order(['final_amount' => 1500, 'paid_at' => $lateNight->setTimezone('UTC')]);
        $this->order(['final_amount' => 500, 'paid_at' => $todayKl->addHour()->setTimezone('UTC')]);

        [$from, $to] = $this->lastNDaysRange(7);
        $days = collect($this->reports->dailyTrend($from, $to, ReportScope::all()));
        $todayRow = $days->firstWhere('date', $todayKl->toDateString());

        $this->assertSame(2000, $todayRow['sales']);
        // ADR-104 R6 — the Overview chart's Orders toggle; empty days are zero-filled too.
        $this->assertSame(2, $todayRow['orders_count']);
        $this->assertSame(0, $days->first()['orders_count']);
    }

    public function test_export_rows_include_recognized_profit_and_affiliate_name(): void
    {
        $affiliate = Affiliate::query()->create(['business_name' => 'Affiliate A', 'markup_pct' => 5]);
        $order = $this->order(['affiliate_id' => $affiliate->id, 'final_amount' => 1000, 'platform_profit' => 50]);
        (new LedgerService)->credit('platform', null, 50, 'order_profit', 'order', $order->id);

        $rows = $this->reports->exportRows(null, null, ReportScope::all())->all();

        $this->assertCount(1, $rows);
        $this->assertSame('Affiliate A', $rows[0]['affiliate_name']);
        $this->assertSame(50, $rows[0]['platform_profit']);
    }

    /** Export-widening follow-up (2026-09-11) — every dimension the on-screen breakdown tabs group by, for external pivot analysis. */
    public function test_export_rows_carry_every_breakdown_dimension(): void
    {
        $reseller = Reseller::query()->create(['business_name' => 'Acme Reseller', 'is_active' => true]);
        $game = Game::query()->create(['name' => 'Mobile Legends', 'slug' => 'mobile-legends']);

        $this->order([
            'game_id' => $game->id,
            'wallet_reseller_id' => $reseller->id,
            'payment_method' => 'fpx',
            'pricing_basis' => 'member',
            'delivery_status' => 'failed',
        ]);

        $rows = $this->reports->exportRows(null, null, ReportScope::all())->all();

        $this->assertSame('Mobile Legends', $rows[0]['game_name']);
        $this->assertSame('fpx', $rows[0]['payment_method']);
        $this->assertSame('Member', $rows[0]['pricing_basis']);
        $this->assertSame('Acme Reseller', $rows[0]['reseller_name']);
        $this->assertSame('failed', $rows[0]['delivery_status']);
        $this->assertSame(0, $rows[0]['platform_profit']); // paid but not delivered — no ledger credit, matches the pinned rule
    }

    /**
     * ADR-104 R8 revision (2026-10-09) — the export's net column is Paid
     * sales: its sum equals the summary, so the export can't drift from the
     * page again (it summed gross final_amount, wallet refunds included).
     */
    public function test_export_net_sales_sums_to_the_summary_paid_sales(): void
    {
        $reseller = Reseller::query()->create(['business_name' => 'Refunded Reseller', 'is_active' => true]);
        $refunded = $this->order(['wallet_reseller_id' => $reseller->id, 'final_amount' => 900, 'delivery_status' => 'failed']);
        (new LedgerService)->credit(LedgerOwnerType::ResellerWallet, $reseller->id, 900, 'wallet_refund', 'order', $refunded->id);
        $this->order(['final_amount' => 1100]);

        $rows = $this->reports->exportRows(null, null, ReportScope::all());

        $this->assertSame($this->reports->summary(null, null, ReportScope::all())['total_sales'], (int) $rows->sum('net_sales'));
        $row = $rows->firstWhere('order_number', $refunded->order_number);
        $this->assertSame(['paid_amount' => 900, 'wallet_refund' => 900, 'net_sales' => 0], array_intersect_key($row, array_flip(['paid_amount', 'wallet_refund', 'net_sales'])));
    }

    /** Item 63: a wallet or wholesale-tier order was exported as "Standard". */
    public function test_export_rows_label_every_pricing_basis(): void
    {
        foreach (['standard', 'member', 'reseller-wallet', 'affiliate'] as $basis) {
            $this->order(['pricing_basis' => $basis, 'order_number' => 'PG-BASIS-'.$basis]);
        }

        $labels = $this->reports->exportRows(null, null, ReportScope::all())->pluck('pricing_basis', 'order_number');

        $this->assertSame('Standard', $labels['PG-BASIS-standard']);
        $this->assertSame('Member', $labels['PG-BASIS-member']);
        $this->assertSame('Reseller wallet', $labels['PG-BASIS-reseller-wallet']);
        $this->assertSame('Affiliate', $labels['PG-BASIS-affiliate']);
    }

    public function test_date_range_from_dates_resolves_kl_calendar_boundaries(): void
    {
        [$from, $to] = $this->reports->dateRangeFromDates('2026-08-01', '2026-08-31');

        $this->assertSame('2026-07-31T16:00:00+00:00', $from->toIso8601String());
        $this->assertSame('2026-08-31T16:00:00+00:00', $to->toIso8601String()); // exclusive — KL midnight of the day AFTER 'to'
    }

    public function test_date_range_from_dates_null_on_either_side_means_unbounded(): void
    {
        [$from, $to] = $this->reports->dateRangeFromDates(null, null);

        $this->assertNull($from);
        $this->assertNull($to);
    }

    public function test_summary_computes_avg_order_value(): void
    {
        $this->order(['final_amount' => 1000]);
        $this->order(['final_amount' => 2000]);

        $summary = $this->reports->summary(null, null, ReportScope::all());

        $this->assertSame(1500, $summary['avg_order_value']);
    }

    public function test_game_breakdown_groups_by_game_and_is_ledger_sourced(): void
    {
        $gameA = Game::query()->create(['name' => 'Mobile Legends', 'slug' => 'mobile-legends']);
        $gameB = Game::query()->create(['name' => 'PUBG Mobile', 'slug' => 'pubg-mobile']);

        $a1 = $this->order(['game_id' => $gameA->id, 'final_amount' => 1000, 'platform_profit' => 100]);
        (new LedgerService)->credit('platform', null, 100, 'order_profit', 'order', $a1->id);
        $this->order(['game_id' => $gameA->id, 'final_amount' => 500]); // delivered but no ledger credit set up below

        $b1 = $this->order(['game_id' => $gameB->id, 'final_amount' => 3000, 'platform_profit' => 300]);
        (new LedgerService)->credit('platform', null, 300, 'order_profit', 'order', $b1->id);

        $rows = app(ReportBreakdowns::class)->gameBreakdown(null, null, ReportScope::all());

        $this->assertSame('PUBG Mobile', $rows[0]['game_name']); // highest sales first
        $this->assertSame(3000, $rows[0]['sales']);
        $this->assertSame(300, $rows[0]['platform_profit']);
        $this->assertSame('Mobile Legends', $rows[1]['game_name']);
        $this->assertSame(1500, $rows[1]['sales']);
        $this->assertSame(2, $rows[1]['orders_count']);
        $this->assertSame(100, $rows[1]['platform_profit']); // second order's profit never credited
    }

    public function test_top_games_respects_limit(): void
    {
        $gameA = Game::query()->create(['name' => 'A', 'slug' => 'a']);
        $gameB = Game::query()->create(['name' => 'B', 'slug' => 'b']);
        $gameC = Game::query()->create(['name' => 'C', 'slug' => 'c']);
        $this->order(['game_id' => $gameA->id, 'final_amount' => 300]);
        $this->order(['game_id' => $gameB->id, 'final_amount' => 200]);
        $this->order(['game_id' => $gameC->id, 'final_amount' => 100]);

        $rows = app(ReportBreakdowns::class)->gameBreakdown(null, null, ReportScope::all(), limit: 2);

        $this->assertCount(2, $rows);
        $this->assertSame('A', $rows[0]['game_name']);
    }

    public function test_payment_method_breakdown_computes_share_of_sales(): void
    {
        $this->order(['payment_method' => 'fpx', 'final_amount' => 3000]);
        $this->order(['payment_method' => 'card', 'final_amount' => 1000]);

        $rows = app(ReportBreakdowns::class)->paymentMethodBreakdown(null, null, ReportScope::all());

        $this->assertSame('fpx', $rows[0]['payment_method']);
        $this->assertSame(75.0, $rows[0]['pct_of_sales']);
        $this->assertSame('card', $rows[1]['payment_method']);
        $this->assertSame(25.0, $rows[1]['pct_of_sales']);
    }

    public function test_payment_method_breakdown_names_the_wallet_that_took_each_payment(): void
    {
        PaymentMethod::query()->create(['channel_code' => 'tng_a', 'label' => "Touch 'n Go eWallet", 'category' => 'ewallet', 'gateway' => 'hitpay']);
        PaymentMethod::query()->create(['channel_code' => 'grab_a', 'label' => 'GrabPay', 'category' => 'ewallet', 'gateway' => 'hitpay']);
        PaymentMethod::query()->create(['channel_code' => 'fpx', 'label' => 'Online Banking (FPX)', 'category' => 'fpx', 'gateway' => 'chip']);
        $this->order(['payment_method' => 'ewallet', 'channel_code' => 'tng_a', 'final_amount' => 3000]);
        $this->order(['payment_method' => 'ewallet', 'channel_code' => 'grab_a', 'final_amount' => 2000]);
        $this->order(['payment_method' => 'ewallet', 'channel_code' => 'grab_a', 'final_amount' => 1000]);
        // A full voucher cover keeps the channel picked at checkout: it stays a voucher row.
        $this->order(['payment_method' => 'voucher', 'channel_code' => 'fpx', 'final_amount' => 500]);
        // An order from before channel codes were stored keeps its category.
        $this->order(['payment_method' => 'fpx', 'channel_code' => null, 'final_amount' => 400]);
        // A category with one method stays one row, even with an old channel code beside the current one (prod: `duitnow_qr` + `dnqr`).
        PaymentMethod::query()->create(['channel_code' => 'dnqr', 'label' => 'DuitNow QR', 'category' => 'duitnow_qr', 'gateway' => 'chip']);
        $this->order(['payment_method' => 'duitnow_qr', 'channel_code' => 'dnqr', 'final_amount' => 700]);
        $this->order(['payment_method' => 'duitnow_qr', 'channel_code' => 'duitnow_qr', 'final_amount' => 300]);

        $rows = collect(app(ReportBreakdowns::class)->paymentMethodBreakdown(null, null, ReportScope::all()))->keyBy(fn ($r) => $r['payment_method'].'|'.$r['channel_code']);

        $this->assertSame(3000, $rows['ewallet|tng_a']['sales']);
        $this->assertSame("Touch 'n Go eWallet", $rows['ewallet|tng_a']['channel_label']);
        $this->assertSame(3000, $rows['ewallet|grab_a']['sales']);
        $this->assertSame(2, $rows['ewallet|grab_a']['orders_count']);
        $this->assertSame('GrabPay', $rows['ewallet|grab_a']['channel_label']);
        $this->assertSame('Voucher (full cover)', $rows['voucher|']['channel_label']);
        $this->assertSame(500, $rows['voucher|']['sales']);
        $this->assertSame('Online Banking (FPX)', $rows['fpx|']['channel_label']);
        $this->assertSame(1000, $rows['duitnow_qr|']['sales']);
        $this->assertSame(2, $rows['duitnow_qr|']['orders_count']);
        $this->assertCount(5, $rows);
    }

    /** ADR-022 2026-12-11 Curlec addendum, decision 4: one method on two gateways names the gateway on each row. */
    public function test_payment_method_breakdown_names_the_gateway_where_a_method_has_two(): void
    {
        PaymentMethod::query()->create(['channel_code' => 'tng_a', 'method_key' => 'tng', 'label' => "Touch 'n Go eWallet", 'category' => 'ewallet', 'gateway' => 'hitpay']);
        PaymentMethod::query()->create(['channel_code' => 'tng_b', 'method_key' => 'tng', 'label' => "Touch 'n Go eWallet", 'category' => 'ewallet', 'gateway' => 'chip']);
        PaymentMethod::query()->create(['channel_code' => 'grab_a', 'method_key' => 'grabpay', 'label' => 'GrabPay', 'category' => 'ewallet', 'gateway' => 'hitpay']);
        $this->order(['payment_method' => 'ewallet', 'channel_code' => 'tng_a', 'final_amount' => 3000]);
        $this->order(['payment_method' => 'ewallet', 'channel_code' => 'tng_b', 'final_amount' => 2000]);
        $this->order(['payment_method' => 'ewallet', 'channel_code' => 'grab_a', 'final_amount' => 1000]);

        $rows = collect(app(ReportBreakdowns::class)->paymentMethodBreakdown(null, null, ReportScope::all()))->keyBy('channel_code');

        $this->assertSame("Touch 'n Go eWallet · HitPay", $rows['tng_a']['channel_label']);
        $this->assertSame("Touch 'n Go eWallet · CHIP", $rows['tng_b']['channel_label']);
        $this->assertSame('GrabPay', $rows['grab_a']['channel_label']);
    }

    public function test_affiliate_breakdown_groups_by_affiliate(): void
    {
        $affiliateA = Affiliate::query()->create(['business_name' => 'Affiliate A', 'markup_pct' => 5]);
        $orderA = $this->order(['affiliate_id' => $affiliateA->id, 'final_amount' => 1000, 'platform_profit' => 40, 'affiliate_profit' => 20]);
        (new LedgerService)->credit('platform', null, 40, 'order_profit', 'order', $orderA->id);
        (new LedgerService)->credit('affiliate', $affiliateA->id, 20, 'order_profit', 'order', $orderA->id);

        $rows = app(ReportBreakdowns::class)->affiliateBreakdown(null, null, ReportScope::all());

        $this->assertSame('Affiliate A', $rows[0]['affiliate_name']);
        $this->assertSame(1000, $rows[0]['sales']);
        $this->assertSame(40, $rows[0]['platform_profit']);
        $this->assertSame(20, $rows[0]['affiliate_profit']);
    }

    public function test_order_status_funnel_counts_by_delivery_status(): void
    {
        $this->order(['delivery_status' => DeliveryStatus::Delivered->value]);
        $this->order(['delivery_status' => DeliveryStatus::Delivered->value]);
        $this->order(['delivery_status' => DeliveryStatus::Failed->value]);

        $funnel = $this->reports->orderStatusFunnel(null, null, ReportScope::all());

        $this->assertSame(3, $funnel['total']);
        $this->assertSame(2, $funnel['by_status']['delivered']);
        $this->assertSame(1, $funnel['by_status']['failed']);
        $this->assertSame(0, $funnel['by_status']['pending']);
        $this->assertSame(66.67, $funnel['success_rate_pct']);
    }

    public function test_daily_breakdown_never_zero_fills_and_sorts_newest_first(): void
    {
        $this->order(['final_amount' => 1000, 'paid_at' => now()->subDays(5)]);
        $this->order(['final_amount' => 2000, 'transaction_fee' => 50, 'paid_at' => now()]);

        $rows = app(ReportBreakdowns::class)->dailyBreakdown(null, null, ReportScope::all());

        $this->assertCount(2, $rows); // no zero-filled gap days in between
        $this->assertSame(2000, $rows[0]['sales']); // newest first
        $this->assertSame(1, $rows[0]['orders_count']);
        $this->assertSame(50, $rows[0]['transaction_fees']);
        $this->assertSame(2000, $rows[0]['avg_order_value']);
    }

    /**
     * ADR-086 PR-1 — the grouped-SQL rewrite's #1 correctness risk: every
     * delivered order carries TWO `order_profit` ledger rows (platform +
     * affiliate split). A naive JOIN-then-GROUP-BY that also sums
     * `final_amount` in the same row set double-counts sales, since the
     * order row is matched twice. These lock in that sales is summed once
     * per order regardless of how many ledger rows it has, across every
     * grouped breakdown dimension.
     */
    public function test_game_breakdown_sales_not_doubled_by_dual_ledger_rows(): void
    {
        $game = Game::query()->create(['name' => 'Mobile Legends', 'slug' => 'mobile-legends']);
        $affiliate = Affiliate::query()->create(['business_name' => 'Affiliate A', 'markup_pct' => 5]);

        $order = $this->order([
            'game_id' => $game->id,
            'affiliate_id' => $affiliate->id,
            'final_amount' => 1100,
            'platform_profit' => 100,
            'affiliate_profit' => 20,
        ]);
        (new LedgerService)->credit('platform', null, 100, 'order_profit', 'order', $order->id);
        (new LedgerService)->credit('affiliate', $affiliate->id, 20, 'order_profit', 'order', $order->id);

        $rows = app(ReportBreakdowns::class)->gameBreakdown(null, null, ReportScope::all());

        $this->assertCount(1, $rows);
        $this->assertSame(1100, $rows[0]['sales']); // not 2200
        $this->assertSame(1, $rows[0]['orders_count']);
        $this->assertSame(100, $rows[0]['platform_profit']);
        $this->assertSame(20, $rows[0]['affiliate_profit']);
    }

    public function test_affiliate_breakdown_sales_not_doubled_by_dual_ledger_rows(): void
    {
        $affiliate = Affiliate::query()->create(['business_name' => 'Affiliate A', 'markup_pct' => 5]);

        $order = $this->order([
            'affiliate_id' => $affiliate->id,
            'final_amount' => 1100,
            'platform_profit' => 100,
            'affiliate_profit' => 20,
        ]);
        (new LedgerService)->credit('platform', null, 100, 'order_profit', 'order', $order->id);
        (new LedgerService)->credit('affiliate', $affiliate->id, 20, 'order_profit', 'order', $order->id);

        $rows = app(ReportBreakdowns::class)->affiliateBreakdown(null, null, ReportScope::all());

        $this->assertCount(1, $rows);
        $this->assertSame(1100, $rows[0]['sales']);
        $this->assertSame(1, $rows[0]['orders_count']);
        $this->assertSame(100, $rows[0]['platform_profit']);
        $this->assertSame(20, $rows[0]['affiliate_profit']);
    }

    public function test_daily_breakdown_sales_not_doubled_by_dual_ledger_rows(): void
    {
        $affiliate = Affiliate::query()->create(['business_name' => 'Affiliate A', 'markup_pct' => 5]);

        $order = $this->order([
            'affiliate_id' => $affiliate->id,
            'final_amount' => 1100,
            'platform_profit' => 100,
            'affiliate_profit' => 20,
        ]);
        (new LedgerService)->credit('platform', null, 100, 'order_profit', 'order', $order->id);
        (new LedgerService)->credit('affiliate', $affiliate->id, 20, 'order_profit', 'order', $order->id);

        $rows = app(ReportBreakdowns::class)->dailyBreakdown(null, null, ReportScope::all());

        $this->assertCount(1, $rows);
        $this->assertSame(1100, $rows[0]['sales']);
        $this->assertSame(1, $rows[0]['orders_count']);
        $this->assertSame(100, $rows[0]['platform_profit']);
        $this->assertSame(20, $rows[0]['affiliate_profit']);
    }

    public function test_daily_trend_sales_not_doubled_by_dual_ledger_rows(): void
    {
        $affiliate = Affiliate::query()->create(['business_name' => 'Affiliate A', 'markup_pct' => 5]);

        $order = $this->order([
            'affiliate_id' => $affiliate->id,
            'final_amount' => 1100,
            'platform_profit' => 100,
            'affiliate_profit' => 20,
        ]);
        (new LedgerService)->credit('platform', null, 100, 'order_profit', 'order', $order->id);
        (new LedgerService)->credit('affiliate', $affiliate->id, 20, 'order_profit', 'order', $order->id);

        $todayKl = CarbonImmutable::now(MalaysiaTime::TIMEZONE)->startOfDay()->toDateString();
        [$from, $to] = $this->lastNDaysRange(7);
        $rows = collect($this->reports->dailyTrend($from, $to, ReportScope::all()));
        $today = $rows->firstWhere('date', $todayKl);

        $this->assertSame(1100, $today['sales']);
        $this->assertSame(100, $today['platform_profit']);
        $this->assertSame(20, $today['affiliate_profit']);
    }

    /**
     * ADR-086 PR-2 — the Reseller-wallet breakdown dimension. `wallet_reseller_id`
     * is a distinct column from `affiliate_id` (ADR-072..075); a wallet order's
     * `affiliate_profit` is always 0 (no revenue-share channel), so this
     * dimension only ever reports platform profit.
     */
    public function test_reseller_breakdown_groups_by_wallet_reseller(): void
    {
        $reseller = Reseller::query()->create(['business_name' => 'Acme Reseller', 'is_active' => true]);

        $order = $this->order([
            'wallet_reseller_id' => $reseller->id,
            'affiliate_profit' => 0,
            'final_amount' => 1000,
            'platform_profit' => 80,
        ]);
        (new LedgerService)->credit('platform', null, 80, 'order_profit', 'order', $order->id);

        // A normal (non-wallet) order in the same range must not leak in here.
        $this->order(['final_amount' => 5000]);

        $rows = app(ReportBreakdowns::class)->resellerBreakdown(null, null, ReportScope::all());

        $this->assertCount(1, $rows);
        $this->assertSame($reseller->id, $rows[0]['reseller_id']);
        $this->assertSame('Acme Reseller', $rows[0]['reseller_name']);
        $this->assertSame(1000, $rows[0]['sales']);
        $this->assertSame(1, $rows[0]['orders_count']);
        $this->assertSame(80, $rows[0]['platform_profit']);
    }

    public function test_reseller_breakdown_keeps_the_name_of_a_soft_deleted_reseller(): void
    {
        $reseller = Reseller::query()->create(['business_name' => 'Gone Reseller', 'is_active' => true]);
        $this->order(['wallet_reseller_id' => $reseller->id, 'final_amount' => 500]);
        $reseller->delete();

        $rows = app(ReportBreakdowns::class)->resellerBreakdown(null, null, ReportScope::all());

        $this->assertSame('Gone Reseller', $rows[0]['reseller_name']);
    }

    public function test_reseller_breakdown_sales_not_doubled_by_dual_ledger_rows(): void
    {
        $reseller = Reseller::query()->create(['business_name' => 'Acme Reseller', 'is_active' => true]);

        $order = $this->order([
            'wallet_reseller_id' => $reseller->id,
            'affiliate_profit' => 20,
            'final_amount' => 1100,
            'platform_profit' => 100,
        ]);
        (new LedgerService)->credit('platform', null, 100, 'order_profit', 'order', $order->id);
        (new LedgerService)->credit('affiliate', null, 20, 'order_profit', 'order', $order->id);

        $rows = app(ReportBreakdowns::class)->resellerBreakdown(null, null, ReportScope::all());

        $this->assertCount(1, $rows);
        $this->assertSame(1100, $rows[0]['sales']); // not 2200
        $this->assertSame(1, $rows[0]['orders_count']);
        $this->assertSame(100, $rows[0]['platform_profit']);
    }

    /**
     * 2026-09-21 fix (ADR-086 addendum, Bug 4) — a `wallet_refund`
     * genuinely reverses a reseller-wallet order's debit, unlike a
     * storefront Voucher's `voucher_discount` (which already nets out of
     * a later redeeming order's own `final_amount`). Real prod evidence:
     * a failed+refunded reseller-wallet order kept counting its full
     * `final_amount` in Sales forever, then counted AGAIN when the
     * refunded balance funded a new order — up to 2x the real cash ever
     * collected. Fixed at the source (`netSalesExpr()`), proven here
     * against both `summary()` and `resellerBreakdown()`.
     */
    public function test_summary_and_reseller_breakdown_net_sales_against_wallet_refund(): void
    {
        $reseller = Reseller::query()->create(['business_name' => 'Naeem Industries', 'is_active' => true]);

        $failedOrder = $this->order([
            'wallet_reseller_id' => $reseller->id,
            'affiliate_profit' => 0,
            'platform_profit' => 0,
            'final_amount' => 34351,
            'delivery_status' => DeliveryStatus::Failed->value,
        ]);
        (new LedgerService)->credit('reseller_wallet', $reseller->id, -34351, 'wallet_debit', 'order', $failedOrder->id);
        (new LedgerService)->credit('reseller_wallet', $reseller->id, 34351, 'wallet_refund', 'order', $failedOrder->id);

        $deliveredOrder = $this->order([
            'wallet_reseller_id' => $reseller->id,
            'affiliate_profit' => 0,
            'platform_profit' => 268,
            'final_amount' => 9194,
        ]);
        (new LedgerService)->credit('platform', null, 268, 'order_profit', 'order', $deliveredOrder->id);

        $summary = $this->reports->summary(null, null, ReportScope::all());
        $this->assertSame(9194, $summary['total_sales']); // 9194 + 0 (34351 - 34351), not 43545
        $this->assertSame(2, $summary['orders_count']); // count is unaffected — both orders still real

        $rows = app(ReportBreakdowns::class)->resellerBreakdown(null, null, ReportScope::all());
        $this->assertSame(9194, $rows[0]['sales']);
    }
}
