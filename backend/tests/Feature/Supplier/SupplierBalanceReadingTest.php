<?php

namespace Tests\Feature\Supplier;

use App\Jobs\ReadSupplierBalanceJob;
use App\Models\AdminUser;
use App\Models\Supplier;
use App\Models\SupplierBalanceReading;
use App\Models\SupplierBalanceSnapshot;
use App\Models\SupplierLedgerEntry;
use App\Models\SupplierTransfer;
use App\Services\Accounting\MonthEndPackBuilder;
use App\Services\Accounting\SupplierBalanceSnapshotService;
use App\Services\Accounting\SupplierFundingService;
use App\Services\Accounting\SupplierLedgerEntryType;
use App\Services\Supplier\SupplierAdapter;
use App\Services\Supplier\SupplierBalanceReader;
use App\Services\Supplier\SupplierResponse;
use App\Support\MalaysiaTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Mockery;
use ReflectionMethod;
use Tests\TestCase;

/**
 * ADR-083 2026-12-04 addendum: the callers of SupplierBalanceReader besides
 * the scheduled command (RefreshSupplierBalancesCommandTest) — a Supplier
 * Funding change, the month-end snapshot and pack, and Accounting's endpoints.
 */
class SupplierBalanceReadingTest extends TestCase
{
    use RefreshDatabase;

    private Supplier $digiflazz;

    private int $calls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->digiflazz = Supplier::query()->create([
            'name' => 'Digiflazz', 'slug' => 'digiflazz', 'driver' => 'digiflazz', 'currency' => 'IDR', 'is_active' => true,
            'api_config' => ['base_url' => 'https://api.digiflazz.com/v1', 'username' => 'u', 'api_key' => 'k', 'testing' => false, 'customer_no_separator' => '|'],
        ]);
    }

    private function supplierReports(float $balance): void
    {
        $adapter = Mockery::mock(SupplierAdapter::class);
        $adapter->shouldReceive('checkBalance')->andReturnUsing(function () use ($balance) {
            $this->calls++;

            return SupplierResponse::success(['balance' => $balance]);
        });
        $this->app->bind('supplier-adapter.digiflazz', fn () => $adapter);
    }

    private function reading(string $takenAt, string $outcome = SupplierBalanceReading::OUTCOME_COMPARED): SupplierBalanceReading
    {
        return SupplierBalanceReading::query()->create([
            'supplier_id' => $this->digiflazz->id, 'taken_at' => $takenAt, 'source' => SupplierBalanceReading::SOURCE_SCHEDULED,
            'outcome' => $outcome, 'reported_balance' => '900', 'ledger_balance' => '1000', 'ledger_entries' => 1, 'in_flight' => [],
        ]);
    }

    /** Decision 3 (Q13): a recorded transfer reads the balance once it commits, so the low-balance chip never lags a top-up. */
    public function test_a_recorded_transfer_queues_a_reading_after_it_commits(): void
    {
        Queue::fake();
        $admin = AdminUser::factory()->create();

        app(SupplierFundingService::class)->recordTransfer($this->digiflazz, now(MalaysiaTime::TIMEZONE)->toDateString(), 'bank', 10000, 0, 'IDR', '1000000.0000', null, null, null, $admin->id);

        Queue::assertPushed(ReadSupplierBalanceJob::class, fn ($job) => $job->supplierId === $this->digiflazz->id);
    }

    public function test_the_transfer_job_stores_a_transfer_reading(): void
    {
        $this->supplierReports(1500.0);

        (new ReadSupplierBalanceJob($this->digiflazz->id))->handle(app(SupplierBalanceReader::class));

        $reading = SupplierBalanceReading::query()->sole();
        $this->assertSame(SupplierBalanceReading::SOURCE_TRANSFER, $reading->source);
        $this->assertEquals(1500.0, $this->digiflazz->fresh()->balance);
    }

    /** Decision 6: the scheduled reading at 00:00 is the month-end one; no second call is made. */
    public function test_the_month_end_snapshot_copies_the_reading_taken_at_midnight(): void
    {
        Carbon::setTestNow('2026-11-30 16:03:00'); // 00:03 KL, 1 December
        $this->supplierReports(1.0);
        $this->reading('2026-11-30 16:00:02');

        app(SupplierBalanceSnapshotService::class)->takeMonthEnd();

        $snapshot = SupplierBalanceSnapshot::query()->sole();
        $this->assertSame(0, $this->calls);
        $this->assertSame('900.0000', $snapshot->reported_balance);
        $this->assertSame('1000.0000', $snapshot->ledger_balance);
        $this->assertSame('2026-11-30 16:00:02', $snapshot->taken_at->utc()->toDateTimeString());
    }

    /** Otherwise the snapshot takes its own reading, stored like any other. */
    public function test_without_a_midnight_reading_the_snapshot_takes_one(): void
    {
        Carbon::setTestNow('2026-11-30 16:00:05');
        $this->supplierReports(1234.0);
        $this->reading('2026-11-30 15:00:00'); // 23:00 KL on the 30th: before the month end

        app(SupplierBalanceSnapshotService::class)->takeMonthEnd();

        $this->assertSame(1, $this->calls);
        $this->assertSame(SupplierBalanceReading::SOURCE_MONTH_END, SupplierBalanceReading::query()->latest('id')->first()->source);
        $this->assertSame('1234.0000', SupplierBalanceSnapshot::query()->sole()->reported_balance);
    }

    /** A moved reading is still a snapshot, with a note that the two figures may be a moment apart. */
    public function test_a_moved_midnight_reading_is_kept_with_a_note(): void
    {
        Carbon::setTestNow('2026-11-30 16:01:00');
        $this->supplierReports(1.0);
        $this->reading('2026-11-30 16:00:01', SupplierBalanceReading::OUTCOME_MOVED);

        app(SupplierBalanceSnapshotService::class)->takeMonthEnd();

        $this->assertStringContainsString('a moment apart', SupplierBalanceSnapshot::query()->sole()->note);
    }

    /** Decision 6: a November top-up recorded after the snapshot is listed, so the pack's ledger figure reconciles to the close. */
    public function test_the_pack_lists_a_top_up_recorded_after_the_snapshot(): void
    {
        SupplierBalanceSnapshot::query()->create(['supplier_id' => $this->digiflazz->id, 'period_month' => '2026-11-01', 'taken_at' => '2026-11-30 16:00:02',
            'source' => SupplierBalanceSnapshot::SOURCE_API, 'reported_balance' => '900', 'ledger_balance' => '1000', 'in_flight' => ['PG-X']]);
        $late = SupplierTransfer::query()->forceCreate(['supplier_id' => $this->digiflazz->id, 'transferred_on' => '2026-11-30', 'source_channel' => 'wise',
            'amount_myr_sent' => 10000, 'fee_myr' => 0, 'currency' => 'IDR', 'amount_foreign_received' => '500000.0000', 'effective_rate' => '0.0002',
            'created_at' => '2026-12-02 03:00:00', 'updated_at' => '2026-12-02 03:00:00']);
        SupplierTransfer::query()->forceCreate(['supplier_id' => $this->digiflazz->id, 'transferred_on' => '2026-12-01', 'source_channel' => 'wise',
            'amount_myr_sent' => 10000, 'fee_myr' => 0, 'currency' => 'IDR', 'amount_foreign_received' => '700000.0000', 'effective_rate' => '0.0002',
            'created_at' => '2026-12-02 03:00:00', 'updated_at' => '2026-12-02 03:00:00']);
        SupplierLedgerEntry::query()->create(['supplier_id' => $this->digiflazz->id, 'type' => SupplierLedgerEntryType::Topup->value, 'amount' => 1000, 'currency' => 'IDR']);

        $rows = (new ReflectionMethod(MonthEndPackBuilder::class, 'supplierRows'))->invoke(app(MonthEndPackBuilder::class), 2026, 11);

        $this->assertCount(1, $rows[0]['reconciling'], 'the December-dated top-up is not a November reconciling item');
        $this->assertStringContainsString("Top-up #{$late->id} dated 2026-11-30", $rows[0]['reconciling'][0]);
        $this->assertStringContainsString('500,000.00', $rows[0]['reconciling'][0]);
        $this->assertSame(['PG-X'], $rows[0]['in_flight']);
    }

    /** Decision 10: Accounting reads the readings; super_admin only. */
    public function test_accounting_lists_a_suppliers_readings_and_the_latest_ones(): void
    {
        $this->reading('2026-12-01 01:00:00');
        $this->reading('2026-12-03 01:00:00');
        Sanctum::actingAs(AdminUser::factory()->superAdmin()->create());

        $this->getJson("/api/accounting/suppliers/{$this->digiflazz->id}/balance-readings?from=2026-12-02")
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.difference', '-100.0000');
        $this->getJson('/api/accounting/supplier-balance-readings/latest')
            ->assertOk()->assertJsonPath("data.{$this->digiflazz->id}.taken_at", '2026-12-03T01:00:00.000000Z');
    }

    public function test_an_ordinary_admin_cannot_read_them(): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'admin']));

        $this->getJson('/api/accounting/supplier-balance-readings/latest')->assertForbidden();
    }
}
