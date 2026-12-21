<?php

namespace Tests\Feature\Supplier;

use App\Jobs\CheckSupplierBufferJob;
use App\Models\AdminUser;
use App\Models\Order;
use App\Models\Supplier;
use App\Services\Accounting\SupplierFundingService;
use App\Services\Backup\BackupFailureAlerter;
use App\Services\Supplier\SupplierAdapter;
use App\Services\Supplier\SupplierBufferAlert;
use App\Services\Supplier\SupplierBufferService;
use App\Services\Supplier\SupplierOrderRequest;
use App\Services\Supplier\SupplierResponse;
use App\Services\Supplier\SupplierStatusCheckRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

/**
 * ADR-115 2026-12-20 addendum: the buffer is the busiest 24 hours of the
 * last 60 days, counted per clock hour, net of refunds; the required balance
 * is the higher of the admin's floor and that forecast; one email per
 * shortage, one more at the urgent level.
 */
class SupplierBufferTest extends TestCase
{
    use RefreshDatabase;

    private function supplier(array $config = [], array $attributes = []): Supplier
    {
        return Supplier::query()->create(array_merge([
            'name' => 'Digiflazz', 'slug' => 'digiflazz', 'driver' => 'digiflazz', 'currency' => 'IDR',
            'is_active' => true, 'balance' => 20_000_000,
            'api_config' => array_merge(['base_url' => 'https://fake.test'], $config),
        ], $attributes));
    }

    /** A drawdown at a Malaysia wall-clock time (stored in UTC, as the app does). */
    private function spend(Supplier $supplier, float $idr, string $malaysiaTime, ?int $orderId = null): void
    {
        DB::table('supplier_ledger_entries')->insert([
            'supplier_id' => $supplier->id, 'type' => 'ORDER_DRAWDOWN', 'amount' => -$idr, 'currency' => 'IDR',
            'reference_type' => 'order', 'reference_id' => $orderId ?? random_int(1, PHP_INT_MAX), 'supplier_reference' => 'ref-'.($orderId ?? 'x'),
            'created_at' => Carbon::parse($malaysiaTime, 'Asia/Kuala_Lumpur')->utc(),
        ]);
    }

    private function topup(Supplier $supplier, float $idr): void
    {
        DB::table('supplier_ledger_entries')->insert([
            'supplier_id' => $supplier->id, 'type' => 'TOPUP', 'amount' => $idr, 'currency' => 'IDR',
            'created_at' => now()->subDays(90),
        ]);
    }

    private function at(string $malaysiaTime): void
    {
        $this->travelTo(Carbon::parse($malaysiaTime, 'Asia/Kuala_Lumpur'));
    }

    private function assess(Supplier $supplier)
    {
        return app(SupplierBufferService::class)->assess($supplier->fresh());
    }

    private function alerter(): Mockery\MockInterface
    {
        return app(BackupFailureAlerter::class);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(BackupFailureAlerter::class, Mockery::spy(BackupFailureAlerter::class));
    }

    /** The supplier gave back an order's charge, recorded as SupplierFundingService::recordOrderRefund() does. */
    private function refund(Supplier $supplier, float $idr, int $orderId, string $malaysiaTime): void
    {
        DB::table('supplier_ledger_entries')->insert([
            'supplier_id' => $supplier->id, 'type' => 'REFUND', 'amount' => $idr, 'currency' => 'IDR',
            'reference_type' => 'order', 'reference_id' => $orderId, 'supplier_reference' => "ref-{$orderId}",
            'created_at' => Carbon::parse($malaysiaTime, 'Asia/Kuala_Lumpur')->utc(),
        ]);
    }

    public function test_the_forecast_is_the_busiest_24_hours_with_quiet_hours_counted_as_zero(): void
    {
        $this->at('2026-11-04 12:00');
        $s = $this->supplier();
        $this->spend($s, 5_000_000, '2026-10-31 20:00');
        $this->spend($s, 2_000_000, '2026-11-01 19:00'); // 23 hours later: inside one 24-hour window
        $this->spend($s, 3_000_000, '2026-11-01 21:00'); // 25 hours after the first: not with it
        $this->spend($s, 99_000_000, '2026-09-04 10:00'); // over 60 days back

        $buffer = $this->assess($s);

        $this->assertSame(24, $buffer->coverHours);
        $this->assertEqualsWithDelta(7_000_000, $buffer->forecast, 0.01);
        $this->assertSame('2026-10-31T12:00:00+00:00', $buffer->busiestFrom?->toIso8601String(), 'the window starts at the first spend hour (20:00 MYT)');
        $this->assertSame('2026-11-01T12:00:00+00:00', $buffer->busiestTo?->toIso8601String());
        $this->assertSame('2026-11-05T04:00:00+00:00', $buffer->coversUntil->toIso8601String(), 'now + 24 hours');
    }

    public function test_the_day_of_the_week_no_longer_matters(): void
    {
        $s = $this->supplier();
        $this->spend($s, 4_000_000, '2026-11-10 10:00');

        $this->at('2026-11-11 12:00'); // Wednesday
        $wednesday = $this->assess($s);
        $this->at('2026-11-12 12:00'); // Thursday: used to jump to a five-day window
        $thursday = $this->assess($s);

        $this->assertSame($wednesday->required, $thursday->required);
        $this->assertSame(24, $thursday->coverHours);
    }

    public function test_cover_and_urgent_hours_come_from_the_supplier_settings(): void
    {
        $this->at('2026-11-04 12:00');
        $s = $this->supplier(['topup_cover_hours' => '12', 'urgent_cover_hours' => '2']);
        $this->spend($s, 1_000_000, '2026-11-03 08:00');
        $this->spend($s, 1_000_000, '2026-11-03 09:00');
        $this->spend($s, 1_000_000, '2026-11-03 19:00');

        $buffer = $this->assess($s);

        $this->assertSame(12, $buffer->coverHours);
        $this->assertSame(2, $buffer->urgentHours);
        $this->assertEqualsWithDelta(3_000_000, $buffer->forecast, 0.01, '08:00–19:59 fits in 12 hours');
        $this->assertEqualsWithDelta(2_000_000, $buffer->urgent, 0.01, 'the busiest 2 hours: 08:00 and 09:00');
    }

    public function test_urgent_hours_never_exceed_the_cover_hours(): void
    {
        $this->at('2026-11-04 12:00');
        $s = $this->supplier(['low_balance_threshold' => '1', 'topup_cover_hours' => '4', 'urgent_cover_hours' => '10']);

        $this->assertSame(4, $this->assess($s)->urgentHours);
    }

    public function test_a_refunded_drawdown_is_not_spend_even_when_the_refund_comes_hours_later(): void
    {
        $this->at('2026-11-04 12:00');
        $s = $this->supplier();
        $this->spend($s, 5_000_000, '2026-11-02 10:00', orderId: 7);
        $this->refund($s, 5_000_000, 7, '2026-11-02 15:00');
        $this->spend($s, 3_000_000, '2026-11-03 10:00', orderId: 8);

        $this->assertEqualsWithDelta(3_000_000, $this->assess($s)->forecast, 0.01);
    }

    public function test_spend_in_the_current_hour_is_seen_at_once_and_past_hours_are_cached(): void
    {
        $this->at('2026-11-04 12:10');
        $s = $this->supplier();
        $this->spend($s, 1_000_000, '2026-11-04 10:00');
        $this->assertEqualsWithDelta(1_000_000, $this->assess($s)->forecast, 0.01);

        $this->spend($s, 2_000_000, '2026-11-04 12:20'); // this hour: read live
        $this->assertEqualsWithDelta(3_000_000, $this->assess($s)->forecast, 0.01);

        DB::table('supplier_ledger_entries')->where('created_at', '<', Carbon::parse('2026-11-04 12:00', 'Asia/Kuala_Lumpur')->utc())->delete();
        $this->assertEqualsWithDelta(3_000_000, $this->assess($s)->forecast, 0.01, 'past hours come from the cache until the hour turns');

        $this->at('2026-11-04 13:05');
        $this->assertEqualsWithDelta(2_000_000, $this->assess($s)->forecast, 0.01, 'a new hour reads the past again');
    }

    public function test_required_is_the_higher_of_the_floor_and_the_forecast_with_its_margin(): void
    {
        $this->at('2026-11-04 12:00');
        $s = $this->supplier(['low_balance_threshold' => '10000000', 'buffer_margin_pct' => '20']);
        $this->spend($s, 8_000_000, '2026-11-03 13:00');

        $this->assertEqualsWithDelta(10_000_000, $this->assess($s)->required, 0.01, 'floor wins over 8M × 1.2 = 9.6M');

        $this->spend($s, 2_000_000, '2026-11-04 12:05'); // this hour, 23 hours after the first
        $this->assertEqualsWithDelta(12_000_000, $this->assess($s)->required, 0.01, 'forecast 10M × 1.2 rises above the floor');
    }

    public function test_nothing_is_watched_without_a_floor_or_any_spend(): void
    {
        $this->at('2026-11-04 12:00');

        $this->assertNull($this->assess($this->supplier()));
    }

    public function test_a_manual_supplier_is_not_assessed(): void
    {
        $s = $this->supplier(['low_balance_threshold' => '1'], ['slug' => 'manual-x', 'driver' => 'manual', 'currency' => 'MYR']);

        $this->assertNull($this->assess($s));
    }

    public function test_the_balance_compared_is_the_lower_of_polled_and_ledger(): void
    {
        $this->at('2026-11-04 12:00');
        $s = $this->supplier(['low_balance_threshold' => '10000000'], ['balance' => 15_000_000]);
        $this->topup($s, 15_000_000);
        $this->spend($s, 6_000_000, '2026-11-04 10:00'); // the ledger saw it, the poll has not yet

        $buffer = $this->assess($s);

        $this->assertEqualsWithDelta(9_000_000, $buffer->balance, 0.01);
        $this->assertTrue($buffer->isShort());
    }

    /** The founder's complaint (2026-12-20): a new email after every order while short, from each Malaysia midnight. */
    public function test_one_email_per_shortage_however_long_it_lasts(): void
    {
        $this->at('2026-11-04 09:00');
        $s = $this->supplier(['low_balance_threshold' => '30000000']); // balance 20M, nothing spent: never urgent
        $alert = app(SupplierBufferAlert::class);

        $alert->check($s->fresh());
        $alert->check($s->fresh());
        $this->at('2026-11-05 00:30'); // past Malaysia midnight, still short
        $s->update(['balance' => 19_000_000]);
        $alert->check($s->fresh());

        $this->alerter()->shouldHaveReceived('alert')->once();
        $this->assertNotNull($s->fresh()->low_balance_alerted_at);
    }

    public function test_the_shortage_ends_only_ten_percent_above_the_required_figure(): void
    {
        $this->at('2026-11-04 09:00');
        $s = $this->supplier(['low_balance_threshold' => '30000000']);
        $alert = app(SupplierBufferAlert::class);
        $alert->check($s->fresh());

        $s->update(['balance' => 32_000_000]); // a refund lifts it just over the line: not short, still the same shortage
        $alert->check($s->fresh());
        $this->assertNotNull($s->fresh()->low_balance_alerted_at);
        $s->update(['balance' => 29_000_000]);
        $alert->check($s->fresh());
        $this->alerter()->shouldHaveReceived('alert')->once();

        $s->update(['balance' => 33_000_000]); // a top-up: 30M + 10%
        $alert->check($s->fresh());
        $this->assertNull($s->fresh()->low_balance_alerted_at, 'the shortage is over, nothing sent on recovery');
        $this->alerter()->shouldHaveReceived('alert')->once();

        $s->update(['balance' => 29_000_000]); // a new shortage
        $alert->check($s->fresh());
        $this->alerter()->shouldHaveReceived('alert')->twice();
    }

    public function test_an_urgent_email_follows_once_when_the_balance_falls_below_the_busiest_six_hours(): void
    {
        $this->at('2026-11-04 12:00');
        $s = $this->supplier([], ['balance' => 9_000_000]);
        $this->spend($s, 8_000_000, '2026-11-03 10:00'); // busiest 6 hours: 8M
        $this->spend($s, 2_000_000, '2026-11-03 20:00'); // busiest 24 hours: 10M
        $alert = app(SupplierBufferAlert::class);

        $alert->check($s->fresh());
        $this->alerter()->shouldHaveReceived('alert')->with('Digiflazz balance is too low', Mockery::any(), 'Supplier balance')->once();

        $s->update(['balance' => 7_000_000]);
        $alert->check($s->fresh());
        $s->update(['balance' => 6_000_000]);
        $alert->check($s->fresh());

        $this->alerter()->shouldHaveReceived('alert')->with('URGENT: Digiflazz balance may run out soon', Mockery::any(), 'Supplier balance')->once();
        $this->alerter()->shouldHaveReceived('alert')->twice();
    }

    public function test_a_drop_straight_past_the_urgent_level_sends_only_the_urgent_email(): void
    {
        $this->at('2026-11-04 12:00');
        $s = $this->supplier([], ['balance' => 1_000_000]);
        $this->spend($s, 8_000_000, '2026-11-03 10:00');

        app(SupplierBufferAlert::class)->check($s->fresh());
        app(SupplierBufferAlert::class)->check($s->fresh());

        $this->alerter()->shouldHaveReceived('alert')->with('URGENT: Digiflazz balance may run out soon', Mockery::any(), 'Supplier balance')->once();
        $this->alerter()->shouldHaveReceived('alert')->once();
        $this->assertNotNull($s->fresh()->low_balance_alerted_at);
    }

    public function test_a_claim_already_taken_by_another_check_sends_nothing(): void
    {
        $this->at('2026-11-04 09:00');
        $s = $this->supplier(['low_balance_threshold' => '30000000']);
        $stale = $s->fresh();
        $s->update(['low_balance_alerted_at' => now()]); // a concurrent check claimed it first

        app(SupplierBufferAlert::class)->check($stale);

        $this->alerter()->shouldNotHaveReceived('alert');
    }

    public function test_a_drawdown_and_a_polled_balance_both_queue_a_check(): void
    {
        Queue::fake();
        $s = $this->supplier();

        $s->recordPolledBalance(123.0, ['last_test_result' => 'success']);
        $this->assertEquals(123.0, (float) $s->fresh()->balance);
        Queue::assertPushed(CheckSupplierBufferJob::class, 1);

        $s->recordPolledBalance(124.0);
        Queue::assertPushed(CheckSupplierBufferJob::class, 1, 'one pending check per supplier is enough');

        $other = $this->supplier([], ['slug' => 'other', 'name' => 'Other']);
        $order = Order::factory()->create(['supplier_id' => $other->id]);
        app(SupplierFundingService::class)->recordOrderDrawdown($order, 5000.0);
        Queue::assertPushed(CheckSupplierBufferJob::class, fn ($job) => $job->supplierId === $other->id);
    }

    public function test_the_daily_refresh_checks_every_active_supplier(): void
    {
        $this->at('2026-11-04 08:00');
        $s = $this->supplier(['low_balance_threshold' => '30000000']);
        $this->app->bind('supplier-adapter.digiflazz', fn () => new class implements SupplierAdapter
        {
            public function checkBalance(): SupplierResponse
            {
                return SupplierResponse::success(['balance' => 20_000_000]);
            }

            public function listProducts(): SupplierResponse
            {
                return SupplierResponse::success([]);
            }

            public function createOrder(SupplierOrderRequest $request): SupplierResponse
            {
                return SupplierResponse::success([]);
            }

            public function checkStatus(SupplierStatusCheckRequest $request): SupplierResponse
            {
                return SupplierResponse::success([]);
            }

            public function validatePlayer(string $playerId, ?string $serverId): SupplierResponse
            {
                return SupplierResponse::success([]);
            }
        });
        // fully configured for the sweep's own gate
        $s->update(['api_config' => ['base_url' => 'x', 'username' => 'u', 'api_key' => 'k', 'testing' => false, 'customer_no_separator' => '|', 'low_balance_threshold' => '30000000']]);

        $this->artisan('app:refresh-supplier-balances')->assertSuccessful();

        $this->alerter()->shouldHaveReceived('alert')->once();
    }

    public function test_the_dashboard_chip_and_the_buffer_endpoint_read_the_same_assessment(): void
    {
        $this->at('2026-11-04 12:00');
        $s = $this->supplier(['low_balance_threshold' => '1000000'], ['balance' => 5_000_000]);
        $this->spend($s, 7_000_000, '2026-11-03 10:00');
        $this->spend($s, 100_000, '2026-11-04 10:00'); // 24 hours apart: forecast 7M > balance 5M > floor 1M; no TOPUP, so the ledger is not in use

        $admin = AdminUser::factory()->create(['role' => 'super_admin']);
        $this->actingAs($admin, 'sanctum');

        $health = $this->getJson('/api/dashboard/health')->assertOk();
        $row = collect($health->json('suppliers'))->firstWhere('id', $s->id);
        $this->assertTrue($row['low_balance'], 'below the forecast although above the floor');

        $this->getJson('/api/dashboard/supplier-buffers')->assertOk()
            ->assertJsonPath('0.supplier_id', $s->id)
            ->assertJsonPath('0.is_short', true)
            ->assertJsonPath('0.cover_hours', 24)
            ->assertJsonPath('0.busiest_from', '2026-11-03T02:00:00+00:00')
            ->assertJsonPath('0.covers_until', '2026-11-05T04:00:00+00:00');
    }
}
