<?php

namespace Tests\Feature\Console;

use App\Models\Order;
use App\Models\Supplier;
use App\Models\SupplierBalanceReading;
use App\Models\SupplierLedgerEntry;
use App\Services\Accounting\SupplierLedgerEntryType;
use App\Services\Backup\BackupFailureAlerter;
use App\Services\CircuitBreaker\CircuitBreaker;
use App\Services\Order\DeliveryStatus;
use App\Services\Supplier\CircuitBreakingSupplierAdapter;
use App\Services\Supplier\SupplierAdapter;
use App\Services\Supplier\SupplierOrderRequest;
use App\Services\Supplier\SupplierResponse;
use App\Services\Supplier\SupplierStatusCheckRequest;
use App\Services\Supplier\ValidationNotSupportedException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/**
 * ADR-083 2026-12-04 addendum (was ADR-069 decision 12's daily refresh): the
 * scheduled balance reading. Writes Supplier.balance and a reading beside the
 * ledger for every active, configured supplier whose interval has passed,
 * decides drift only at a reading, and never lets one supplier's failure
 * abort the run.
 */
class RefreshSupplierBalancesCommandTest extends TestCase
{
    use RefreshDatabase;

    private function fakeAdapter(bool $success, ?float $balance): SupplierAdapter
    {
        return new class($success, $balance) implements SupplierAdapter
        {
            public function __construct(private readonly bool $success, private readonly ?float $balance) {}

            public function checkBalance(): SupplierResponse
            {
                return $this->success
                    ? SupplierResponse::success(['balance' => $this->balance])
                    : SupplierResponse::failure('rc45', 'IP not whitelisted', true);
            }

            public function listProducts(): SupplierResponse
            {
                throw new RuntimeException('not used');
            }

            public function createOrder(SupplierOrderRequest $request): SupplierResponse
            {
                throw new RuntimeException('not used');
            }

            public function checkStatus(SupplierStatusCheckRequest $request): SupplierResponse
            {
                throw new RuntimeException('not used');
            }

            public function validatePlayer(string $playerId, ?string $serverId): SupplierResponse
            {
                throw new ValidationNotSupportedException('not used');
            }
        };
    }

    private function configuredGamevion(array $config = []): Supplier
    {
        return Supplier::query()->create([
            'name' => 'Gamevion',
            'slug' => 'gamevion',
            'is_active' => true,
            'currency' => 'MYR',
            'api_config' => array_merge(
                ['base_url' => 'https://api.gamevion.com', 'bearer_token' => 't', 'api_key' => 'k', 'sandbox' => false],
                $config,
            ),
        ]);
    }

    public function test_it_writes_the_refreshed_balance(): void
    {
        $supplier = $this->configuredGamevion();
        $this->app->bind('supplier-adapter.gamevion', fn () => $this->fakeAdapter(true, 812.50));

        $this->artisan('app:refresh-supplier-balances')->assertSuccessful();

        $this->assertEquals(812.50, $supplier->fresh()->balance);
        $this->assertSame('success', $supplier->fresh()->last_test_result);
    }

    /** ADR-115 2026-11-05 addendum: the daily sweep runs the buffer check (floor 100, no spend yet). */
    public function test_it_warns_and_emails_when_the_balance_is_below_the_buffer(): void
    {
        $alerter = Mockery::spy(BackupFailureAlerter::class);
        $this->app->instance(BackupFailureAlerter::class, $alerter);
        $this->configuredGamevion(['low_balance_threshold' => '100']);
        $this->app->bind('supplier-adapter.gamevion', fn () => $this->fakeAdapter(true, 40.0));

        Log::shouldReceive('warning')
            ->once()
            ->withArgs(fn (string $message, array $ctx) => $message === 'Supplier balance is below its buffer'
                && $ctx['supplier'] === 'gamevion'
                && $ctx['balance'] === 40.0
                && $ctx['required'] === 100.0);

        $this->artisan('app:refresh-supplier-balances')->assertSuccessful();

        $alerter->shouldHaveReceived('alert')->once();
    }

    public function test_it_does_not_warn_when_no_threshold_is_set(): void
    {
        $this->configuredGamevion();
        $this->app->bind('supplier-adapter.gamevion', fn () => $this->fakeAdapter(true, 1.0));

        Log::shouldReceive('warning')->never();

        $this->artisan('app:refresh-supplier-balances')->assertSuccessful();
    }

    public function test_it_records_a_failure_without_aborting(): void
    {
        $supplier = $this->configuredGamevion();
        $this->app->bind('supplier-adapter.gamevion', fn () => $this->fakeAdapter(false, null));

        $this->artisan('app:refresh-supplier-balances')->assertSuccessful();

        $this->assertStringContainsString('failed', $supplier->fresh()->last_test_result);
    }

    private function ledgerTopup(Supplier $supplier, float $amount): void
    {
        SupplierLedgerEntry::query()->create(['supplier_id' => $supplier->id, 'type' => SupplierLedgerEntryType::Topup->value, 'amount' => $amount, 'currency' => 'MYR']);
    }

    /** Two scheduled runs one reading interval apart (default 60 minutes). */
    private function readTwice(): void
    {
        $this->artisan('app:refresh-supplier-balances')->assertSuccessful();
        $this->travel(61)->minutes();
        $this->artisan('app:refresh-supplier-balances')->assertSuccessful();
    }

    /**
     * ADR-083 decision 6 (2026-11-15: and emails; 2026-12-04 decision 5: only
     * when the previous compared reading shows the same difference).
     */
    public function test_it_emails_when_two_compared_readings_show_the_same_drift(): void
    {
        $alerter = Mockery::spy(BackupFailureAlerter::class);
        $this->app->instance(BackupFailureAlerter::class, $alerter);
        $supplier = $this->configuredGamevion(['drift_threshold' => '10']);
        $this->ledgerTopup($supplier, 700.0);
        $this->app->bind('supplier-adapter.gamevion', fn () => $this->fakeAdapter(true, 812.50));

        $this->artisan('app:refresh-supplier-balances')->assertSuccessful();
        $alerter->shouldNotHaveReceived('alert');
        $this->assertFalse(SupplierBalanceReading::query()->sole()->is_drifted, 'one reading alone is the delivery/drawdown race, not drift');

        $this->travel(61)->minutes();
        $this->artisan('app:refresh-supplier-balances')->assertSuccessful();

        $alerter->shouldHaveReceived('alert')->once()->withArgs(fn (string $context, string $message, string $area) => $area === 'Supplier ledger'
            && str_contains($message, '112.50') && str_contains($message, 'manual adjustment'));
        $this->assertTrue(SupplierBalanceReading::query()->latest('id')->first()->is_drifted);
        $this->assertNotNull($supplier->fresh()->drift_alerted_at);
    }

    /** Decision 8: the drift email goes once per Malaysia day, however many readings drift. */
    public function test_the_drift_email_goes_once_a_day(): void
    {
        $this->travelTo(now()->setTimezone('Asia/Kuala_Lumpur')->setTime(8, 0)->utc());
        $alerter = Mockery::spy(BackupFailureAlerter::class);
        $this->app->instance(BackupFailureAlerter::class, $alerter);
        $supplier = $this->configuredGamevion(['drift_threshold' => '10']);
        $this->ledgerTopup($supplier, 700.0);
        $this->app->bind('supplier-adapter.gamevion', fn () => $this->fakeAdapter(true, 812.50));

        $this->readTwice();
        $this->travel(61)->minutes();
        $this->artisan('app:refresh-supplier-balances')->assertSuccessful();

        $alerter->shouldHaveReceived('alert')->once();
        $this->assertSame(2, SupplierBalanceReading::query()->where('is_drifted', true)->count(), 'the second and third readings both drift; only the first of them emails');
    }

    /** A difference that changes between readings is not drift: the second reading is a new instant. */
    public function test_a_difference_that_changes_is_not_drift(): void
    {
        $alerter = Mockery::spy(BackupFailureAlerter::class);
        $this->app->instance(BackupFailureAlerter::class, $alerter);
        $supplier = $this->configuredGamevion(['drift_threshold' => '10']);
        $this->ledgerTopup($supplier, 700.0);
        $balances = [812.50, 750.00];
        $this->app->bind('supplier-adapter.gamevion', function () use (&$balances) {
            return $this->fakeAdapter(true, array_shift($balances));
        });

        $this->readTwice();

        $alerter->shouldNotHaveReceived('alert');
        $this->assertSame(0, SupplierBalanceReading::query()->where('is_drifted', true)->count());
    }

    /** ADR-083 2026-11-15 addendum, decision 4: an order the supplier holds but hasn't settled moves its balance before our ledger. */
    public function test_a_reading_with_an_order_in_flight_is_not_compared(): void
    {
        $alerter = Mockery::spy(BackupFailureAlerter::class);
        $this->app->instance(BackupFailureAlerter::class, $alerter);
        $supplier = $this->configuredGamevion(['drift_threshold' => '10']);
        $this->ledgerTopup($supplier, 700.0);
        $order = Order::factory()->create(['supplier_id' => $supplier->id, 'delivery_status' => DeliveryStatus::Pending]);
        $this->app->bind('supplier-adapter.gamevion', fn () => $this->fakeAdapter(true, 812.50));

        $this->readTwice();

        $alerter->shouldNotHaveReceived('alert');
        $reading = SupplierBalanceReading::query()->latest('id')->first();
        $this->assertSame(SupplierBalanceReading::OUTCOME_IN_FLIGHT, $reading->outcome);
        $this->assertSame([$order->order_number], $reading->in_flight);
        $this->assertFalse($reading->is_drifted);
    }

    /** 2026-11-15 decision 2: Needs Review is not in flight, so it can drift, and the email counts it. */
    public function test_the_drift_email_names_orders_awaiting_review(): void
    {
        $alerter = Mockery::spy(BackupFailureAlerter::class);
        $this->app->instance(BackupFailureAlerter::class, $alerter);
        $supplier = $this->configuredGamevion(['drift_threshold' => '10']);
        $this->ledgerTopup($supplier, 700.0);
        Order::factory()->create(['supplier_id' => $supplier->id, 'delivery_status' => DeliveryStatus::NeedsReview]);
        $this->app->bind('supplier-adapter.gamevion', fn () => $this->fakeAdapter(true, 812.50));

        $this->readTwice();

        $alerter->shouldHaveReceived('alert')->once()->withArgs(fn (string $context, string $message) => str_contains($message, '1 order(s) or combo leg(s) in Needs Review'));
    }

    /**
     * Decision 2: a ledger row written while the call is out makes the reading
     * "moved", never compared, so a delivery recorded mid-call can't look like drift.
     */
    public function test_a_ledger_write_during_the_call_marks_the_reading_moved(): void
    {
        $supplier = $this->configuredGamevion(['drift_threshold' => '10']);
        $this->ledgerTopup($supplier, 700.0);
        $this->app->bind('supplier-adapter.gamevion', fn () => new class($supplier) implements SupplierAdapter
        {
            public function __construct(private readonly Supplier $supplier) {}

            public function checkBalance(): SupplierResponse
            {
                SupplierLedgerEntry::query()->create(['supplier_id' => $this->supplier->id, 'type' => SupplierLedgerEntryType::OrderDrawdown->value, 'amount' => -50.0, 'currency' => 'MYR']);

                return SupplierResponse::success(['balance' => 650.0]);
            }

            public function listProducts(): SupplierResponse
            {
                throw new RuntimeException('not used');
            }

            public function createOrder(SupplierOrderRequest $request): SupplierResponse
            {
                throw new RuntimeException('not used');
            }

            public function checkStatus(SupplierStatusCheckRequest $request): SupplierResponse
            {
                throw new RuntimeException('not used');
            }

            public function validatePlayer(string $playerId, ?string $serverId): SupplierResponse
            {
                throw new ValidationNotSupportedException('not used');
            }
        });

        $this->artisan('app:refresh-supplier-balances')->assertSuccessful();

        $reading = SupplierBalanceReading::query()->sole();
        $this->assertSame(SupplierBalanceReading::OUTCOME_MOVED, $reading->outcome);
        $this->assertEquals(650.0, $reading->ledger_balance);
        $this->assertSame(2, $reading->ledger_entries);
    }

    /** Decision 3: read once per interval (default 60 minutes, set per supplier), not on every five-minute run. */
    public function test_it_reads_only_when_the_interval_has_passed(): void
    {
        $supplier = $this->configuredGamevion(['balance_reading_minutes' => '30']);
        $this->app->bind('supplier-adapter.gamevion', fn () => $this->fakeAdapter(true, 812.50));

        $this->artisan('app:refresh-supplier-balances')->assertSuccessful();
        $this->travel(10)->minutes();
        $this->artisan('app:refresh-supplier-balances')->assertSuccessful();
        $this->assertSame(1, SupplierBalanceReading::query()->count());

        $this->travel(20)->minutes();
        $this->artisan('app:refresh-supplier-balances')->assertSuccessful();
        $this->assertSame(2, SupplierBalanceReading::query()->count());
        $this->assertNotNull($supplier->fresh()->balance_checked_at);
    }

    public function test_it_does_not_warn_on_drift_when_no_drift_threshold_is_set(): void
    {
        $supplier = $this->configuredGamevion();
        SupplierLedgerEntry::query()->create([
            'supplier_id' => $supplier->id,
            'type' => SupplierLedgerEntryType::Topup->value,
            'amount' => 1.0, // wildly different from the polled 812.50, but unwatched
            'currency' => 'MYR',
        ]);
        $this->app->bind('supplier-adapter.gamevion', fn () => $this->fakeAdapter(true, 812.50));

        Log::shouldReceive('warning')->never();

        $this->artisan('app:refresh-supplier-balances')->assertSuccessful();
    }

    public function test_it_skips_a_supplier_that_is_not_fully_configured(): void
    {
        Supplier::query()->create([
            'name' => 'Digiflazz', 'slug' => 'digiflazz', 'is_active' => true, 'currency' => 'IDR',
            'api_config' => ['base_url' => 'https://api.digiflazz.com'], // missing username/api_key/testing/separator
        ]);

        $this->artisan('app:refresh-supplier-balances')->assertSuccessful();

        $this->assertSame(0, SupplierBalanceReading::query()->count());
    }

    private function configuredDigiflazz(): Supplier
    {
        return Supplier::query()->create([
            'name' => 'Digiflazz', 'slug' => 'digiflazz', 'driver' => 'digiflazz', 'is_active' => true, 'currency' => 'IDR',
            'api_config' => ['base_url' => 'https://api.digiflazz.com', 'username' => 'u', 'api_key' => 'k', 'testing' => false, 'customer_no_separator' => '|'],
        ]);
    }

    /**
     * Item 130 (2026-10-22 prod): Gamevion refused connections and the
     * thrown ConnectionException aborted the sweep, so Digiflazz was never
     * refreshed and the CRITICAL task went red. Through the real breaker
     * decorator an unreachable supplier is an ordinary failure now.
     */
    public function test_an_unreachable_supplier_does_not_stop_the_others_or_fail_the_task(): void
    {
        $gamevion = $this->configuredGamevion();
        $digiflazz = $this->configuredDigiflazz();
        $this->app->bind('supplier-adapter.gamevion', fn () => new CircuitBreakingSupplierAdapter(
            $this->throwingAdapter(new ConnectionException('cURL error 7: Failed to connect')),
            new CircuitBreaker('test-'.uniqid(), failureThreshold: 3, cooldownSeconds: 60),
        ));
        $this->app->bind('supplier-adapter.digiflazz', fn () => $this->fakeAdapter(true, 797643.0));

        $this->artisan('app:refresh-supplier-balances')->assertSuccessful();

        $this->assertStringContainsString('CONNECTION_FAILED', $gamevion->fresh()->last_test_result);
        $this->assertEquals(797643.0, $digiflazz->fresh()->balance);
    }

    /** A bug (not an outage) in one supplier still lets the rest refresh, then fails the task so health pages. */
    public function test_an_unexpected_error_skips_only_that_supplier_and_fails_the_task(): void
    {
        $gamevion = $this->configuredGamevion();
        $digiflazz = $this->configuredDigiflazz();
        $this->app->bind('supplier-adapter.gamevion', fn () => $this->throwingAdapter(new RuntimeException('boom')));
        $this->app->bind('supplier-adapter.digiflazz', fn () => $this->fakeAdapter(true, 797643.0));

        $this->artisan('app:refresh-supplier-balances')->assertFailed();

        $this->assertStringContainsString('boom', $gamevion->fresh()->last_test_result);
        $this->assertEquals(797643.0, $digiflazz->fresh()->balance);
    }

    private function throwingAdapter(\Throwable $e): SupplierAdapter
    {
        return new class($e) implements SupplierAdapter
        {
            public function __construct(private readonly \Throwable $e) {}

            public function checkBalance(): SupplierResponse
            {
                throw $this->e;
            }

            public function listProducts(): SupplierResponse
            {
                throw new RuntimeException('not used');
            }

            public function createOrder(SupplierOrderRequest $request): SupplierResponse
            {
                throw new RuntimeException('not used');
            }

            public function checkStatus(SupplierStatusCheckRequest $request): SupplierResponse
            {
                throw new RuntimeException('not used');
            }

            public function validatePlayer(string $playerId, ?string $serverId): SupplierResponse
            {
                throw new ValidationNotSupportedException('not used');
            }
        };
    }
}
