<?php

namespace Tests\Feature\Services\Accounting;

use App\Models\Order;
use App\Models\Supplier;
use App\Models\SupplierBalanceSnapshot;
use App\Models\SupplierLedgerEntry;
use App\Services\Accounting\SupplierBalanceSnapshotService;
use App\Services\Accounting\SupplierLedgerEntryType;
use App\Services\Order\DeliveryStatus;
use App\Services\Supplier\SupplierAdapter;
use App\Services\Supplier\SupplierResponse;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Mockery;
use Tests\TestCase;

/**
 * ADR-083 2026-11-25 addendum, decision 9: at the instant a month ends, each
 * API supplier's own balance is kept beside our ledger's, with the orders
 * still in flight, so the month-end pack can compare them in the supplier's
 * currency. A close runs days later, when the balance has moved on.
 */
class SupplierBalanceSnapshotTest extends TestCase
{
    use RefreshDatabase;

    private Supplier $digiflazz;

    protected function setUp(): void
    {
        parent::setUp();
        // 00:00 KL on 1 December = 16:00 UTC on 30 November.
        Carbon::setTestNow('2026-11-30 16:00:05');
        $this->digiflazz = Supplier::query()->create([
            'name' => 'Digiflazz', 'slug' => 'digiflazz', 'driver' => 'digiflazz', 'currency' => 'IDR', 'is_active' => true,
            'api_config' => ['base_url' => 'https://api.digiflazz.com/v1', 'username' => 'u', 'api_key' => 'k', 'testing' => false, 'customer_no_separator' => '|'],
        ]);
        $this->entry(SupplierLedgerEntryType::Topup, '1000000', '2026-11-02 02:00:00');
        $this->entry(SupplierLedgerEntryType::OrderDrawdown, '-250000', '2026-11-20 02:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function entry(SupplierLedgerEntryType $type, string $amount, string $at, ?int $orderId = null): SupplierLedgerEntry
    {
        return SupplierLedgerEntry::query()->forceCreate([
            'supplier_id' => $this->digiflazz->id, 'type' => $type->value, 'amount' => $amount, 'currency' => 'IDR',
            'reference_type' => $orderId === null ? 'supplier_transfer' : 'order', 'reference_id' => $orderId ?? 1, 'created_at' => $at,
        ]);
    }

    private function adapterAnswers(SupplierResponse $response): void
    {
        $adapter = Mockery::mock(SupplierAdapter::class);
        $adapter->shouldReceive('checkBalance')->andReturn($response);
        $this->app->bind('supplier-adapter.digiflazz', fn () => $adapter);
    }

    public function test_the_month_end_snapshot_keeps_the_suppliers_balance_ours_and_the_orders_in_flight(): void
    {
        $this->adapterAnswers(SupplierResponse::success(['balance' => 748500.0]));
        Order::factory()->create(['supplier_id' => $this->digiflazz->id, 'order_number' => 'PG-INFLIGHT', 'delivery_status' => DeliveryStatus::Pending]);

        app(SupplierBalanceSnapshotService::class)->takeMonthEnd();

        $snapshot = SupplierBalanceSnapshot::query()->sole();
        $this->assertSame('2026-11-01', $snapshot->period_month->toDateString());
        $this->assertSame('api', $snapshot->source);
        $this->assertSame('748500.0000', $snapshot->reported_balance);
        $this->assertSame('750000.0000', $snapshot->ledger_balance);
        $this->assertSame(['PG-INFLIGHT'], $snapshot->in_flight);
    }

    public function test_a_second_run_for_the_same_month_keeps_the_first_snapshot(): void
    {
        $this->adapterAnswers(SupplierResponse::success(['balance' => 748500.0]));
        app(SupplierBalanceSnapshotService::class)->takeMonthEnd();
        Carbon::setTestNow('2026-11-30 16:30:00');
        $this->adapterAnswers(SupplierResponse::success(['balance' => 1.0]));

        app(SupplierBalanceSnapshotService::class)->takeMonthEnd();

        $this->assertSame('748500.0000', SupplierBalanceSnapshot::query()->sole()->reported_balance);
    }

    public function test_when_the_supplier_cant_be_reached_the_months_last_order_balance_is_used(): void
    {
        $this->adapterAnswers(SupplierResponse::failure('timeout', 'Supplier unreachable'));
        $order = Order::factory()->delivered()->create([
            'supplier_id' => $this->digiflazz->id, 'order_number' => 'PG-LAST', 'delivered_at' => '2026-11-20 02:00:00',
            'supplier_response' => ['status' => 'Sukses', 'buyer_last_saldo' => 750000],
        ]);
        SupplierLedgerEntry::query()->where('type', SupplierLedgerEntryType::OrderDrawdown->value)->update(['reference_type' => 'order', 'reference_id' => $order->id]);

        app(SupplierBalanceSnapshotService::class)->takeMonthEnd();

        $snapshot = SupplierBalanceSnapshot::query()->sole();
        $this->assertSame('last_order', $snapshot->source);
        $this->assertSame('750000.0000', $snapshot->reported_balance);
        $this->assertSame('750000.0000', $snapshot->ledger_balance);
        $this->assertStringContainsString('PG-LAST', $snapshot->note);
    }

    public function test_nothing_is_taken_on_any_day_but_the_first(): void
    {
        $this->adapterAnswers(SupplierResponse::success(['balance' => 748500.0]));
        Carbon::setTestNow('2026-11-15 04:00:00');

        $this->assertSame(0, app(SupplierBalanceSnapshotService::class)->takeMonthEnd());
        $this->assertSame(0, SupplierBalanceSnapshot::query()->count());
    }

    public function test_with_no_answer_and_no_order_the_snapshot_says_so(): void
    {
        $this->adapterAnswers(SupplierResponse::failure('timeout', 'Supplier unreachable'));

        app(SupplierBalanceSnapshotService::class)->takeMonthEnd();

        $snapshot = SupplierBalanceSnapshot::query()->sole();
        $this->assertNull($snapshot->reported_balance);
        $this->assertSame('750000.0000', $snapshot->ledger_balance);
        $this->assertStringContainsString('Supplier unreachable', $snapshot->note);
    }

    public function test_the_command_is_scheduled_at_midnight_kuala_lumpur_on_the_first(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains($e->command ?? '', 'app:snapshot-supplier-balances'));

        $this->assertNotNull($event);
        $this->assertSame('0 0 1 * *', $event->expression);
        $this->assertSame('Asia/Kuala_Lumpur', $event->timezone);
    }
}
