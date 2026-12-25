<?php

namespace Tests\Feature\Services\Report;

use App\Models\Membership;
use App\Models\Order;
use App\Models\PaymentSettlement;
use App\Models\SettledTransaction;
use App\Models\Voucher;
use App\Services\Accounting\MonthlyAccountingSummaryService;
use App\Services\Ledger\LedgerService;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\PaymentStatus;
use App\Services\Region\Region;
use App\Services\Report\ReportBreakdowns;
use App\Services\Report\ReportScope;
use App\Services\Report\ReportService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * ADR-154 decision 28 (PR 6): Reports narrowed to a region. Every figure the
 * region filter narrows adds back up to the unfiltered figure across the
 * regions; the company-level lines (bridges, reseller rebates) exist only
 * unfiltered; the FX card is the books' FX line, by charge currency.
 */
class ReportRegionFilterTest extends TestCase
{
    use RefreshDatabase;

    private ReportService $reports;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reports = app(ReportService::class);
        $this->travelTo(CarbonImmutable::parse('2026-12-20 04:00:00', 'UTC'));
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private function december(): array
    {
        return $this->reports->dateRangeFromDates('2026-12-01', '2026-12-31');
    }

    private function order(Region $region, int $selling, int $profit, array $overrides = []): Order
    {
        $order = Order::query()->create(array_merge([
            'placed_via' => 'storefront',
            'affiliate_id' => $this->primaryAffiliate()->id,
            'order_number' => 'PG-R'.(++$this->n),
            'customer_email' => 'buyer@example.com',
            'player_id' => '123456',
            'cost_price' => $selling - $profit,
            'standard_selling_price' => $selling,
            'selling_price' => $selling,
            'transaction_fee' => 0,
            'final_amount' => $selling,
            'platform_profit' => $profit,
            'affiliate_profit' => 0,
            'region' => $region->value,
            'currency' => $region->currency(),
            'payment_status' => PaymentStatus::Paid->value,
            'paid_at' => now(),
            'delivery_status' => DeliveryStatus::Delivered->value,
            'recognised_at' => now(),
            'is_test' => false,
        ], $overrides));
        (new LedgerService)->credit('platform', null, $profit, 'order_profit', 'order', $order->id);

        return $order;
    }

    private function settle(?Order $order, string $currency, int $amountSen, ?int $localGrossSen, string $settledOn = '2026-12-18', string $type = 'order'): void
    {
        $settlement = PaymentSettlement::query()->create([
            'gateway' => 'hitpay', 'currency' => 'MYR', 'date_from' => $settledOn, 'date_to' => $settledOn,
            'matched_gross_sen' => 0, 'matched_fee_sen' => 0, 'matched_net_sen' => 0,
            'file_gross_sen' => $amountSen, 'file_fee_sen' => 0, 'file_net_sen' => $amountSen, 'adjustment_sen' => 0,
            'status' => 'matched', 'original_filename' => 'x',
        ]);
        SettledTransaction::query()->create([
            'gateway' => 'hitpay', 'transaction_id' => 't'.(++$this->n), 'payment_ref' => 'r'.$this->n,
            'matched_type' => $localGrossSen === null ? null : $type, 'matched_id' => $order?->id ?? ($localGrossSen === null ? null : 999),
            'local_gross_sen' => $localGrossSen, 'local_fee_sen' => 0,
            'amount_sen' => $amountSen, 'fee_sen' => 0, 'net_amount_sen' => $amountSen,
            'charge_currency' => $currency, 'charge_amount_minor' => 336,
            'acquirer' => 'x', 'settled_on' => $settledOn, 'payment_settlement_id' => $settlement->id,
        ]);
    }

    private function seedThreeRegions(): void
    {
        $this->order(Region::MY, 1000, 100);
        $this->order(Region::MY, 2000, 150);
        $this->order(Region::SG, 1080, 90);
        $this->order(Region::PH, 700, 60);
    }

    public function test_every_narrowed_figure_adds_up_across_the_regions(): void
    {
        $this->seedThreeRegions();
        [$from, $to] = $this->december();
        $all = ReportScope::all();
        $sum = fn (callable $figure) => array_sum(array_map(fn (Region $r) => $figure(new ReportScope(region: $r)), Region::cases()));

        foreach (['total_sales', 'orders_count', 'platform_profit'] as $key) {
            $this->assertSame(
                $this->reports->summary($from, $to, $all)[$key],
                $sum(fn (ReportScope $s) => $this->reports->summary($from, $to, $s)[$key]),
                $key,
            );
        }

        $this->assertSame(3000, $this->reports->summary($from, $to, new ReportScope(region: Region::MY))['total_sales']);
        $this->assertSame(1080, $this->reports->summary($from, $to, new ReportScope(region: Region::SG))['total_sales']);
        $this->assertSame(90, $this->reports->summary($from, $to, new ReportScope(region: Region::SG))['platform_profit']);

        $games = fn (ReportScope $s) => array_sum(array_column(app(ReportBreakdowns::class)->gameBreakdown($from, $to, $s), 'platform_profit'));
        $this->assertSame($games($all), $sum($games));
    }

    public function test_membership_fees_and_store_credit_follow_the_region(): void
    {
        foreach ([[Region::MY, 890], [Region::SG, 630], [Region::PH, 319]] as [$region, $fee]) {
            $membership = Membership::query()->create([
                'affiliate_id' => $this->primaryAffiliate()->id, 'email' => "m-{$region->value}@example.com",
                'membership_plan_id' => 1, 'region' => $region->value, 'status' => 'active',
                'cycle_started_at' => now(), 'quota_remaining_minor' => 10000, 'expires_at' => now()->addDays(30),
            ]);
            (new LedgerService)->credit('platform', null, $fee, 'membership_fee', 'membership', $membership->id);
            Voucher::query()->create([
                'affiliate_id' => $this->primaryAffiliate()->id, 'code' => 'VC-'.$region->value, 'customer_email' => 'b@example.com',
                'amount' => $fee, 'remaining' => $fee, 'currency' => $region->currency(), 'status' => 'active', 'reason' => 'test',
            ]);
        }
        [$from, $to] = $this->december();

        $this->assertSame(630, app(ReportBreakdowns::class)->membershipBreakdown($from, $to, new ReportScope(region: Region::SG))['membership_fee_revenue']);
        $this->assertSame(890 + 630 + 319, app(ReportBreakdowns::class)->membershipBreakdown($from, $to, ReportScope::all())['membership_fee_revenue']);
        $this->assertSame(319, $this->reports->outstandingStoreCredit(new ReportScope(region: Region::PH)));
        $this->assertSame(890 + 630 + 319, $this->reports->outstandingStoreCredit(ReportScope::all()));

        // Item 229: the Report Assistant's view splits fees by region as this page does.
        foreach (Region::cases() as $region) {
            $this->assertSame(
                app(ReportBreakdowns::class)->membershipBreakdown($from, $to, new ReportScope(region: $region))['membership_fee_revenue'],
                (int) DB::table('llm_report_membership_fees')->where('region', $region->value)->sum('amount'),
                $region->value,
            );
        }
    }

    public function test_company_lines_exist_only_unfiltered(): void
    {
        [$from, $to] = $this->december();

        $this->assertNotNull(app(ReportBreakdowns::class)->resellerRebates($from, $to, ReportScope::all()));
        $this->assertNull(app(ReportBreakdowns::class)->resellerRebates($from, $to, new ReportScope(region: Region::MY)));
        $this->assertTrue(ReportScope::all()->isCompanyWide());
        $this->assertFalse((new ReportScope(region: Region::MY))->isCompanyWide());
    }

    public function test_the_fx_card_is_the_books_fx_line_split_by_charge_currency(): void
    {
        $sg = $this->order(Region::SG, 1080, 90);
        $sgLate = $this->order(Region::SG, 1080, 90);
        $ph = $this->order(Region::PH, 700, 60);
        $this->order(Region::SG, 1080, 90); // paid, not settled yet
        $this->settle($sg, 'SGD', 1069, 1080);                       // −11
        $this->settle($sgLate, 'SGD', 1120, 1080);                   // +40
        $this->settle($ph, 'PHP', 705, 700);                         // +5
        $this->settle(null, 'SGD', 1200, 1080, type: 'membership_checkout_attempt'); // a membership: +120, has no order
        $this->settle(null, 'PHP', 500, null);                       // unmatched: no book, all processing
        $this->settle(null, 'SGD', 999, 1000, '2026-11-30');         // settled last month
        [$from, $to] = $this->december();

        $sgCard = $this->reports->foreignExchange($from, $to, new ReportScope(region: Region::SG));
        $phCard = $this->reports->foreignExchange($from, $to, new ReportScope(region: Region::PH));
        $myCard = $this->reports->foreignExchange($from, $to, new ReportScope(region: Region::MY));
        $allCard = $this->reports->foreignExchange($from, $to, ReportScope::all());

        $this->assertSame(['settled_fx_sen' => -11 + 40 + 120, 'unsettled_orders' => 1], $sgCard);
        $this->assertSame(['settled_fx_sen' => 5, 'unsettled_orders' => 0], $phCard);
        $this->assertSame(['settled_fx_sen' => 0, 'unsettled_orders' => 0], $myCard);

        $book = app(MonthlyAccountingSummaryService::class)->profitLines(...MonthlyAccountingSummaryService::monthBounds(2026, 12))['foreign_exchange_gain_loss_sen'];
        $this->assertSame($book, $allCard['settled_fx_sen']);
        $this->assertSame($book, $sgCard['settled_fx_sen'] + $phCard['settled_fx_sen'] + $myCard['settled_fx_sen']);
    }

    public function test_the_fx_card_is_hidden_under_an_affiliate_filter(): void
    {
        [$from, $to] = $this->december();

        $this->assertNull($this->reports->foreignExchange($from, $to, new ReportScope(affiliateId: $this->primaryAffiliate()->id)));
    }
}
