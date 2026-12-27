<?php

namespace Tests\Concurrency;

use App\Models\Game;
use App\Models\Order;
use App\Models\Package;
use App\Models\Reseller;
use App\Models\ResellerTier;
use App\Models\Supplier;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use Illuminate\Support\Facades\Process;
use Tests\Concerns\FreshMigratedDatabase;
use Tests\TestCase;

/**
 * ADR-159 decision 12 and its stress test: portal orders sent at the same
 * moment, in separate processes on real MySQL.
 *
 * Requires: docker compose up -d (backend/docker-compose.yml)
 * Run with: php artisan test -c phpunit.concurrency.xml
 */
class PortalOrderingConcurrencyTest extends TestCase
{
    // Not RefreshDatabase — see LedgerWithdrawConcurrencyTest for why.
    use FreshMigratedDatabase;

    private Reseller $reseller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->primaryAffiliate();

        $supplier = Supplier::query()->create(['name' => 'Race', 'slug' => 'portal-race', 'api_config' => [], 'currency' => 'MYR']);
        $game = Game::query()->create(['name' => 'Race Game', 'slug' => 'race-game', 'reseller_code' => 'RACE', 'is_active' => true]);
        Package::query()->create([
            'game_id' => $game->id, 'name' => '14', 'denomination' => 14, 'cost_price' => 900, 'standard_selling_price' => 900,
            'supplier_id' => $supplier->id, 'supplier_package_ref' => 'A', 'is_active' => true,
        ]);
        $tier = ResellerTier::query()->create(['name' => 'Gold', 'markup_percent' => 5, 'is_active' => true, 'sort_order' => 1]);
        $this->reseller = Reseller::query()->create([
            'business_name' => 'Race', 'reseller_tier_id' => $tier->id, 'is_active' => true, 'portal_ordering_pilot' => true,
        ]);
        app(LedgerService::class)->openAccount(LedgerOwnerType::ResellerWallet, $this->reseller->id);
    }

    public function test_a_double_click_places_and_charges_one_order(): void
    {
        $this->fund(5000);

        $outcomes = $this->race('same-key', 'same-key');

        $numbers = array_unique(array_map(fn (string $o) => explode(':', $o)[1], $outcomes));
        $this->assertCount(1, $numbers, json_encode($outcomes));
        $this->assertStringStartsWith('PG-', reset($numbers));
        $this->assertSame(1, Order::query()->count());
        $this->assertSame(5000 - 945, $this->balance());
    }

    public function test_two_orders_cannot_spend_the_same_balance(): void
    {
        $this->fund(1000); // enough for one at 945

        $outcomes = $this->race('key-a', 'key-b');

        $this->assertCount(1, array_filter($outcomes, fn ($o) => str_starts_with($o, 'placed:')), json_encode($outcomes));
        $this->assertContains('refused:insufficient_balance', $outcomes);
        $this->assertSame(1, Order::query()->count());
        $this->assertSame(55, $this->balance());
    }

    private function fund(int $sen): void
    {
        app(LedgerService::class)->credit(LedgerOwnerType::ResellerWallet, $this->reseller->id, $sen, 'wallet_topup');
    }

    private function balance(): int
    {
        return app(LedgerService::class)->balance(LedgerOwnerType::ResellerWallet, $this->reseller->id);
    }

    /** @return list<string> */
    private function race(string ...$keys): array
    {
        $env = ['APP_ENV' => 'testing', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'DB_CONNECTION' => 'mysql', 'DB_URL' => ''];
        foreach (['host', 'port', 'database', 'username', 'password'] as $part) {
            $env['DB_'.strtoupper($part)] = (string) config("database.connections.mysql.{$part}");
        }
        $startAt = (string) (microtime(true) + 3);

        $runs = array_map(function (string $key) use ($env, $startAt) {
            $file = tempnam(sys_get_temp_dir(), 'portal_order_test_');

            return [$file, Process::path(base_path())->env($env)->start([
                PHP_BINARY, 'artisan', 'app:portal-order-test-place', (string) $this->reseller->id, 'RACE-14', '945', $key, $startAt, $file,
            ])];
        }, $keys);

        return array_values(array_map(function (array $run) {
            $result = $run[1]->wait();
            $outcome = (string) file_get_contents($run[0]);
            unlink($run[0]);

            return $outcome !== '' ? $outcome : 'crashed:'.mb_substr($result->output().$result->errorOutput(), 0, 600);
        }, $runs));
    }
}
