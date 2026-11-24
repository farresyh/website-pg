<?php

namespace Tests\Concurrency;

use App\Models\Game;
use App\Models\LateSupplierResult;
use App\Models\Order;
use App\Models\OrderResendAttempt;
use App\Models\Package;
use App\Models\Supplier;
use App\Models\SupplierReference;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\PaymentStatus;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * ADR-102 2026-11-24 addendum, decisions 4 and 9 (F4): a late Success on a
 * superseded reference and the failover follow-up both take the order lock,
 * so the follow-up is either never sent (the Success landed first) or the
 * Success is kept against the delivered order (the send landed first). It is
 * never sent with the Success unrecorded, and never left NotStarted.
 *
 * Requires: docker compose up -d (backend/docker-compose.yml)
 * Run with: php artisan test -c phpunit.concurrency.xml
 */
class SupersededReferenceConcurrencyTest extends TestCase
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

    /** An order failed over from REF-OLD: NotStarted, no reference, its failover row pending. */
    private function failedOverOrder(): Order
    {
        $supplier = Supplier::query()->create(['name' => 'Digiflazz', 'slug' => 'digiflazz', 'api_config' => [], 'currency' => 'IDR', 'is_active' => true]);
        $game = Game::query()->create(['name' => 'Mobile Legends', 'slug' => 'mobile-legends']);
        $sibling = Package::query()->create([
            'game_id' => $game->id, 'name' => '86 Diamonds', 'denomination' => 86, 'cost_price' => 1050,
            'standard_selling_price' => 1150, 'markup_percent' => 15, 'is_active' => true,
            'supplier_id' => $supplier->id, 'supplier_package_ref' => 'ML86_PG2',
        ]);

        $order = Order::query()->create([
            'placed_via' => 'storefront',
            'affiliate_id' => $this->primaryAffiliate()->id,
            'order_number' => 'KRS-SUPERSEDED-RACE',
            'customer_email' => 'race@example.com',
            'player_id' => '123456',
            'game_id' => $game->id,
            'package_id' => $sibling->id,
            'supplier_id' => $supplier->id,
            'supplier_product_ref' => 'ML86_PG2',
            'cost_price' => 1050,
            'standard_selling_price' => 1150,
            'selling_price' => 1150,
            'transaction_fee' => 10,
            'final_amount' => 1160,
            'platform_profit' => 100,
            'affiliate_profit' => 0,
            'payment_status' => PaymentStatus::Paid->value,
            'delivery_status' => DeliveryStatus::NotStarted->value,
        ]);
        SupplierReference::register($supplier->id, 'REF-OLD', $order->id, null, 'ML86_PG1');
        OrderResendAttempt::query()->create([
            'order_id' => $order->id, 'attempt_type' => 'failover', 'package_id' => $sibling->id,
            'cost_price_sen' => 1050, 'standard_selling_price_sen' => 1150, 'outcome' => 'pending',
        ]);

        return $order;
    }

    private function startSuperseded(Order $order, string $resultFile)
    {
        return Process::path(base_path())->env(self::ENV)
            ->start([PHP_BINARY, 'artisan', 'app:supplier-reference-test-superseded', (string) $order->supplier_id, 'REF-OLD', $resultFile]);
    }

    private function read(string $file): string
    {
        return tap((string) file_get_contents($file), fn () => unlink($file));
    }

    public function test_a_superseded_success_waiting_on_the_follow_up_send_is_kept_against_the_delivered_order(): void
    {
        $order = $this->failedOverOrder();
        $readyFile = tempnam(sys_get_temp_dir(), 'superseded_ready_');
        unlink($readyFile);
        [$fulfillResult, $webhookResult] = [tempnam(sys_get_temp_dir(), 'superseded_f_'), tempnam(sys_get_temp_dir(), 'superseded_w_')];

        $fulfill = Process::path(base_path())->env(self::ENV)
            ->start([PHP_BINARY, 'artisan', 'app:order-fulfillment-test-fulfill', (string) $order->id, $fulfillResult, $readyFile, '2']);
        $deadline = microtime(true) + 20;
        while (! file_exists($readyFile) && microtime(true) < $deadline) {
            usleep(50_000);
        }
        $this->assertFileExists($readyFile, 'The follow-up never reached the supplier call');
        @unlink($readyFile);

        $webhook = $this->startSuperseded($order, $webhookResult);
        $fulfill->wait();
        $webhook->wait();

        $this->assertSame('success', $this->read($fulfillResult), $fulfill->errorOutput());
        $this->assertSame('recorded', $this->read($webhookResult), $webhook->errorOutput());
        $this->assertSame(DeliveryStatus::Delivered, Order::query()->findOrFail($order->id)->delivery_status);
        $this->assertSame('REF-OLD', LateSupplierResult::query()->sole()->supplier_reference);
    }

    public function test_racing_freely_the_follow_up_is_sent_with_the_success_recorded_or_not_sent_at_all(): void
    {
        $order = $this->failedOverOrder();
        [$fulfillResult, $webhookResult] = [tempnam(sys_get_temp_dir(), 'superseded_f_'), tempnam(sys_get_temp_dir(), 'superseded_w_')];

        $webhook = $this->startSuperseded($order, $webhookResult);
        $fulfill = Process::path(base_path())->env(self::ENV)
            ->start([PHP_BINARY, 'artisan', 'app:order-fulfillment-test-fulfill', (string) $order->id, $fulfillResult]);
        $webhook->wait();
        $fulfill->wait();

        $this->assertSame('recorded', $this->read($webhookResult), $webhook->errorOutput());
        $this->read($fulfillResult);
        $fresh = Order::query()->findOrFail($order->id);
        $this->assertContains($fresh->delivery_status, [DeliveryStatus::Delivered, DeliveryStatus::Failed]);
        $this->assertSame($fresh->delivery_status === DeliveryStatus::Delivered ? 1 : 0, SupplierReference::query()->where('order_id', $order->id)->count() - 1, 'A send registers a second reference');
        $this->assertSame(1, LateSupplierResult::query()->count());
        $this->assertNotSame('pending', OrderResendAttempt::query()->where('order_id', $order->id)->where('attempt_type', 'failover')->sole()->outcome);
    }
}
