<?php

namespace Tests\Feature\Services\Accounting;

use App\Models\AdminUser;
use App\Models\Campaign;
use App\Models\Order;
use App\Models\PromoCode;
use App\Services\Accounting\CashPositionService;
use App\Services\Accounting\MonthlyAccountingSummaryService;
use App\Services\Accounting\TransactionRegisterCsv;
use App\Services\Accounting\TransactionRegisterService;
use App\Services\Campaign\CampaignFeeSchedule;
use App\Services\Payment\Chip\ChipGateway;
use App\Services\Report\ReportBridges;
use App\Support\Keyset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * ADR-083 2026-12-29 addendum, decision 12: a month's rows are read a batch at
 * a time, and reading them in batches changes no sen and loses no row. Every
 * order here sells at RM10.00, costs RM9.00 and pays a RM1.00 fee, so each
 * total is known without the code under test.
 */
class AccountingBoundedMemoryTest extends TestCase
{
    use RefreshDatabase;

    /** More than two batches, and not a whole number of them. */
    private const ORDERS = 2_345;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-05 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Many orders in one second, on both edges of November in Kuala Lumpur, and one second outside each. */
    private function november(?int $attributedPromoCodeId = null): void
    {
        $row = Order::factory()->delivered()->make([
            'paid_at' => '2026-11-10 04:00:00', 'payment_gateway' => ChipGateway::KEY, 'attributed_promo_code_id' => $attributedPromoCodeId,
            'supplier_response' => ['raw' => str_repeat('x', 2_000)],
        ])->getAttributes();
        $at = fn (int $i) => match (true) {
            $i === 0 => '2026-10-31 15:59:59',              // October's last second
            $i <= 40 => '2026-10-31 16:00:00',              // November's first
            $i <= 80 => '2026-11-30 15:59:59',              // November's last
            $i === 81 => '2026-11-30 16:00:00',             // December's first
            default => Carbon::parse('2026-11-01 00:00:00')->addMinutes(intdiv($i, 5) * 60)->toDateTimeString(),
        };
        $orders = $ledger = [];
        foreach (range(0, self::ORDERS + 1) as $i) {
            $orders[] = [...$row, 'id' => $i + 1, 'order_number' => "PG-{$i}", 'payment_ref' => "ref-{$i}", 'paid_at' => $at($i), 'recognised_at' => $at($i), 'created_at' => $at($i), 'updated_at' => $at($i)];
            $ledger[] = ['owner_type' => 'platform', 'type' => 'order_profit', 'amount' => 100, 'reference_type' => 'order', 'reference_id' => $i + 1, 'created_at' => $at($i)];
        }
        foreach (array_chunk($orders, 200) as $chunk) {
            DB::table('orders')->insert($chunk);
        }
        foreach (array_chunk($ledger, 200) as $chunk) {
            DB::table('ledger_entries')->insert($chunk);
        }
    }

    public function test_a_long_list_is_read_whole_once_and_oldest_first(): void
    {
        $this->november();

        $ids = Keyset::lazy(Order::query()->select(['id', 'paid_at']), 'paid_at', size: 100)->collect()->pluck('id')->all();

        // collect() keeps keys, so a batch whose keys started again would overwrite the one before it.
        $this->assertSame(Order::query()->orderBy('paid_at')->orderBy('id')->pluck('id')->all(), $ids);
        $this->assertCount(self::ORDERS + 2, $ids);
    }

    public function test_a_month_of_many_batches_adds_up_to_the_sen(): void
    {
        $campaign = Campaign::query()->create(['affiliate_id' => Order::factory()->make()->affiliate_id, 'name' => 'KOL']);
        $campaign->fees()->create(['monthly_fee_sen' => 5_000, 'revenue_share_bp' => 200, 'from_month' => '2026-11-01']);
        $code = PromoCode::query()->create(['campaign_id' => $campaign->id, 'code' => 'KOL', 'discount_percent' => 5, 'budget_sen' => 1]);
        $this->november($code->id);

        $lines = app(MonthlyAccountingSummaryService::class)->forPeriod(2026, 11);
        $this->assertSame([self::ORDERS * 1_000, self::ORDERS * 900, self::ORDERS * 900, self::ORDERS, self::ORDERS * 100], [
            $lines['sales_revenue_sen'], $lines['cogs_sen'], $lines['cogs_at_order_cost_sen'], $lines['cogs_fallback_order_count'], $lines['operating_profit_sen'],
        ]);

        // The fee the page reads and the statement a close freezes are one figure: RM50 and 2% of the sales.
        $payable = 5_000 + intdiv(self::ORDERS * 1_000 * 200, 10_000);
        $statement = app(CampaignFeeSchedule::class)->monthFigures($campaign->load('fees'), '2026-11');
        $this->assertSame([$payable, $payable], [$lines['kol_fees_accrued_sen'], $statement['payable_sen']]);
        $this->assertCount(self::ORDERS, $statement['lines']);

        // Nothing is settled, so every payment so far less its fee is in transit; October's one is still owed too.
        $position = app(CashPositionService::class);
        $this->assertSame([(self::ORDERS + 1) * 1_000, self::ORDERS + 1], [$position->asOf(2026, 11)['assets']['chip_unsettled_net_sen'], $position->asOf(2026, 11)['chip_unsettled_count']]);
        $this->assertSame($position->asOf(2026, 11), $position->lines(2026, 11)['position']);

        [$from, $to] = array_map(fn ($at) => $at->toImmutable(), MonthlyAccountingSummaryService::monthBounds(2026, 11));
        $bridge = app(ReportBridges::class)->accountingBridge($from, $to);
        $this->assertSame([self::ORDERS * 1_000, 0], [$bridge['recognised_revenue'], $bridge['unexplained_difference']]);
    }

    public function test_the_register_pages_and_the_export_list_the_same_rows_once(): void
    {
        Sanctum::actingAs(AdminUser::factory()->superAdmin()->create());
        $this->november();
        // Other sources in the same second as forty orders.
        foreach (range(1, 6) as $n) {
            DB::table('ledger_entries')->insert(['owner_type' => 'reseller_wallet', 'owner_id' => 1, 'type' => 'wallet_topup', 'amount' => $n, 'created_at' => '2026-11-30 15:59:59']);
        }
        [$from, $to] = MonthlyAccountingSummaryService::monthBounds(2026, 11);
        $register = app(TransactionRegisterService::class);

        $export = array_column($register->rows($from, $to)->all(), 'reference');
        $this->assertCount(self::ORDERS + 6, $export);
        $this->assertCount(self::ORDERS + 6, array_unique($export));

        $pages = [];
        for ($page = 1; ($page - 1) * 200 < count($export); $page++) {
            $response = $this->getJson("/api/accounting/transactions?from=2026-11-01&to=2026-11-30&page={$page}&per_page=100000")->assertOk();
            $this->assertSame([self::ORDERS + 6, 200], [$response->json('total'), $response->json('per_page')]);
            array_push($pages, ...array_column($response->json('data'), 'reference'));
        }
        $this->assertSame($export, $pages);

        $credits = $register->rows($from, $to, 'reseller_wallet_manual_credit');
        $this->assertSame([6, 21], [$credits->count(), $credits->sum('net_sen')]);
        $this->assertSame(6, $register->paginate($from, $to, 'reseller_wallet_manual_credit', 1)->total());
        $this->assertSame([], $register->rows($from, $to, 'no_such_type')->all());

        $file = tmpfile();
        TransactionRegisterCsv::write($file, $register->rows($from, $to));
        rewind($file);
        $csv = array_map(fn (string $line) => str_getcsv($line, escape: ''), explode("\n", trim(stream_get_contents($file))));
        $this->assertCount(1 + count($export) + 2, $csv);
        $subtotal = collect($csv)->first(fn (array $line) => $line[1] === 'order' && $line[2] === 'SUBTOTAL');
        $this->assertSame(['23450.00', '2345.00', '21105.00', '2345.00'], [$subtotal[6], $subtotal[10], $subtotal[11], $subtotal[12]]);
    }

    /** Loading the month at once took 29 KB an order in MySQL (2 GB for 70,000), with no ceiling. */
    public function test_memory_does_not_grow_with_the_month(): void
    {
        $this->november();
        [$from, $to] = MonthlyAccountingSummaryService::monthBounds(2026, 11);

        foreach ([
            'the Monthly Summary' => fn () => app(MonthlyAccountingSummaryService::class)->forPeriod(2026, 11),
            'the cash position' => fn () => app(CashPositionService::class)->asOf(2026, 11),
            'the Register' => fn () => app(TransactionRegisterService::class)->paginate($from, $to, null, 100),
            'the export' => fn () => TransactionRegisterCsv::write(fopen('php://temp', 'r+'), app(TransactionRegisterService::class)->rows($from, $to)),
        ] as $what => $read) {
            gc_collect_cycles();
            memory_reset_peak_usage();
            $before = memory_get_usage();
            $read();
            $this->assertLessThan(32, (memory_get_peak_usage() - $before) / 1_048_576, "{$what} (MB)");
        }
    }
}
