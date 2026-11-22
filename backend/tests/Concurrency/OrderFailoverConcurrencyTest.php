<?php

namespace Tests\Concurrency;

use App\Models\AdminUser;
use App\Models\Game;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\OrderResendAttempt;
use App\Models\Package;
use App\Models\Reseller;
use App\Models\Supplier;
use App\Models\Voucher;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\PaymentStatus;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * ADR-147 "Concurrency proofs required in PR 3": a failover or a hold is
 * decided under the order lock before Failed is ever written, so nothing
 * that acts on Failed (the wallet auto-refund, an admin settle) or on the
 * old reference (a second webhook) can interleave with it, and a released
 * hold is sent once however many entry points race.
 *
 * Subprocesses run with QUEUE_CONNECTION=null: the requeued FulfillOrderJob
 * is the next attempt, not part of what is raced here.
 *
 * Requires: docker compose up -d (backend/docker-compose.yml)
 * Run with: php artisan test -c phpunit.concurrency.xml
 */
class OrderFailoverConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private const ENV = [
        'APP_ENV' => 'testing',
        'DB_CONNECTION' => 'mysql',
        'DB_HOST' => '127.0.0.1',
        'DB_PORT' => '3306',
        'DB_DATABASE' => 'kerox',
        'DB_USERNAME' => 'kerox',
        'DB_PASSWORD' => 'kerox',
        'QUEUE_CONNECTION' => 'null',
    ];

    private Package $sibling;

    private function order(array $overrides = []): Order
    {
        $supplier = Supplier::query()->create(['name' => 'Digiflazz', 'slug' => 'digiflazz', 'api_config' => [], 'currency' => 'IDR', 'is_active' => true]);
        $game = Game::query()->create(['name' => 'Mobile Legends', 'slug' => 'mobile-legends']);
        $package = fn (string $ref, int $cost) => Package::query()->create([
            'game_id' => $game->id, 'name' => '86 Diamonds', 'denomination' => 86, 'cost_price' => $cost,
            'standard_selling_price' => $cost, 'markup_percent' => 15, 'is_active' => true,
            'supplier_id' => $supplier->id, 'supplier_package_ref' => $ref,
        ]);
        $first = $package('ML86_PG1', 1000);
        $this->sibling = $package('ML86_PG2', 1050);

        return Order::query()->create(array_merge([
            'placed_via' => 'storefront',
            'affiliate_id' => $this->primaryAffiliate()->id,
            'order_number' => 'KRS-FAILOVER-RACE',
            'customer_email' => 'race@example.com',
            'player_id' => '123456',
            'game_id' => $game->id,
            'package_id' => $first->id,
            'supplier_id' => $supplier->id,
            'supplier_product_ref' => 'ML86_PG1',
            'cost_price' => 1000,
            'standard_selling_price' => 1150,
            'selling_price' => 1150,
            'transaction_fee' => 10,
            'final_amount' => 1160,
            'platform_profit' => 150,
            'affiliate_profit' => 0,
            'payment_status' => PaymentStatus::Paid->value,
            'delivery_status' => DeliveryStatus::NotStarted->value,
        ], $overrides));
    }

    /** Starts a fulfill that answers rc 66 after holding the lock for 2 s, and waits until it is inside the supplier call. */
    private function startRefusedFulfill(Order $order, string $resultFile)
    {
        $readyFile = tempnam(sys_get_temp_dir(), 'failover_ready_');
        unlink($readyFile);

        $process = Process::path(base_path())->env(self::ENV)
            ->start([PHP_BINARY, 'artisan', 'app:order-fulfillment-test-fulfill', (string) $order->id, $resultFile, $readyFile, '2', '66']);

        $deadline = microtime(true) + 20;
        while (! file_exists($readyFile) && microtime(true) < $deadline) {
            usleep(50_000);
        }
        $this->assertFileExists($readyFile, 'The fulfill never reached the supplier call');
        @unlink($readyFile);

        return $process;
    }

    private function assertFailedOverOnce(Order $order): Order
    {
        $fresh = Order::query()->findOrFail($order->id);

        $this->assertSame(DeliveryStatus::NotStarted, $fresh->delivery_status);
        $this->assertSame($this->sibling->id, $fresh->package_id);
        $this->assertSame(1050, $fresh->cost_price);
        $this->assertSame(1, OrderResendAttempt::query()->where('order_id', $order->id)->where('attempt_type', 'failover')->count());

        return $fresh;
    }

    public function test_a_failover_never_leaves_a_failed_wallet_order_for_the_auto_refund_sweep(): void
    {
        $reseller = Reseller::query()->create(['business_name' => 'Acme', 'is_active' => true]);
        app(LedgerService::class)->openAccount(LedgerOwnerType::ResellerWallet, $reseller->id);
        $order = $this->order(['wallet_reseller_id' => $reseller->id, 'placed_via' => 'reseller_api']);
        $resultFile = tempnam(sys_get_temp_dir(), 'failover_result_');

        $fulfill = $this->startRefusedFulfill($order, $resultFile);
        $sweep = Process::path(base_path())->env(self::ENV)->start([PHP_BINARY, 'artisan', 'app:refund-failed-wallet-orders']);

        $fulfill->wait();
        $swept = $sweep->wait();
        $result = file_get_contents($resultFile);
        unlink($resultFile);

        $this->assertSame('success', $result);
        $this->assertTrue($swept->successful(), $swept->errorOutput());
        $this->assertFailedOverOnce($order);
        $this->assertSame(0, LedgerEntry::query()->where('reference_id', $order->id)->count(), 'No wallet refund may be booked');
    }

    public function test_an_admin_settle_racing_a_failover_is_refused(): void
    {
        $order = $this->order();
        $admin = AdminUser::factory()->create(['role' => 'admin']);
        $fulfillResult = tempnam(sys_get_temp_dir(), 'failover_result_');
        $settleResult = tempnam(sys_get_temp_dir(), 'failover_settle_');

        $fulfill = $this->startRefusedFulfill($order, $fulfillResult);
        $settle = Process::path(base_path())->env(self::ENV)
            ->start([PHP_BINARY, 'artisan', 'app:order-test-settle', (string) $order->id, (string) $admin->id, $settleResult]);

        $fulfill->wait();
        $settle->wait();
        $settled = file_get_contents($settleResult);
        unlink($fulfillResult);
        unlink($settleResult);

        $this->assertStringStartsWith('failed:', $settled, 'Settle must refuse an order that is failing over: '.$settle->errorOutput());
        $this->assertFailedOverOnce($order);
        $this->assertSame(0, Voucher::query()->where('order_id', $order->id)->count());
    }

    public function test_a_released_hold_is_sent_once_when_its_delayed_job_races_the_reconcile_redispatch(): void
    {
        $order = $this->order(['fulfil_not_before' => now()->subSecond()]);
        OrderResendAttempt::query()->create([
            'order_id' => $order->id, 'attempt_type' => 'hold', 'package_id' => $order->package_id,
            'cost_price_sen' => 1000, 'standard_selling_price_sen' => 1150, 'outcome' => 'pending',
        ]);
        $files = [tempnam(sys_get_temp_dir(), 'release_a_'), tempnam(sys_get_temp_dir(), 'release_b_')];

        $processes = array_map(fn (string $file) => Process::path(base_path())->env(self::ENV)
            ->start([PHP_BINARY, 'artisan', 'app:order-fulfillment-test-fulfill', (string) $order->id, $file]), $files);
        array_walk($processes, fn ($p) => $p->wait());
        $outcomes = array_map(fn (string $file) => tap(file_get_contents($file), fn () => unlink($file)), $files);

        $this->assertCount(1, array_filter($outcomes, fn ($r) => $r === 'success'), json_encode($outcomes));
        $this->assertCount(1, array_filter($outcomes, fn ($r) => str_starts_with($r, 'failed:')), json_encode($outcomes));
        $fresh = Order::query()->findOrFail($order->id);
        $this->assertSame(DeliveryStatus::Delivered, $fresh->delivery_status);
        $this->assertSame(2, LedgerEntry::query()->where('reference_id', $order->id)->count(), 'Profit credited once');
        $this->assertSame(['hold:success'], OrderResendAttempt::query()->where('order_id', $order->id)->pluck('outcome', 'attempt_type')
            ->map(fn ($outcome, $type) => "{$type}:{$outcome}")->values()->all());
    }

    public function test_two_webhooks_for_the_refused_reference_fail_over_once(): void
    {
        $order = $this->order(['delivery_status' => DeliveryStatus::Pending->value, 'reference_number' => 'REF-RACE-1']);
        $files = [tempnam(sys_get_temp_dir(), 'webhook_a_'), tempnam(sys_get_temp_dir(), 'webhook_b_')];

        $processes = array_map(fn (string $file) => Process::path(base_path())->env(self::ENV)
            ->start([PHP_BINARY, 'artisan', 'app:order-finalize-pending-delivery-test-finalize', (string) $order->id, $file, '66']), $files);
        array_walk($processes, fn ($p) => $p->wait());
        $outcomes = array_map(fn (string $file) => tap(file_get_contents($file), fn () => unlink($file)), $files);

        $this->assertCount(1, array_filter($outcomes, fn ($r) => $r === 'success'), json_encode($outcomes));
        $this->assertCount(1, array_filter($outcomes, fn ($r) => str_starts_with($r, 'failed:')), json_encode($outcomes));
        $fresh = $this->assertFailedOverOnce($order);
        $this->assertNull($fresh->reference_number);
    }
}
