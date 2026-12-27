<?php

namespace Tests\Concurrency;

use App\Models\AdminUser;
use App\Models\Affiliate;
use App\Models\EventPromo;
use App\Models\Game;
use App\Models\LedgerEntry;
use App\Models\Package;
use App\Models\PromoCodeRedemption;
use App\Models\Supplier;
use App\Models\Voucher;
use App\Models\Withdrawal;
use App\Services\Affiliate\AffiliateFunds;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use Illuminate\Support\Facades\Process;
use Tests\Concerns\FreshMigratedDatabase;
use Tests\Support\EventPromoFixtures;
use Tests\TestCase;

/**
 * ADR-158 decisions 4, 5, 8, 13 and 26 in two genuinely separate
 * processes: the last of a budget goes to one order, one customer gets one
 * discount, and an affiliate's balance is never promised twice.
 *
 * Requires: docker compose up -d (backend/docker-compose.yml)
 * Run with: php artisan test -c phpunit.concurrency.xml
 */
class EventPromoConcurrencyTest extends TestCase
{
    use EventPromoFixtures;
    use FreshMigratedDatabase;

    public function test_two_customers_racing_the_last_of_a_budget_never_go_over_it(): void
    {
        $catalog = $this->catalog();
        // 5% of 1200 is 60: room for one.
        $this->eventPromo($this->primaryAffiliate(), ['budget_sen' => 100]);

        $outcomes = $this->race([
            $this->checkout($catalog, 'a', '--email=a@example.com', '--player=1'),
            $this->checkout($catalog, 'b', '--email=b@example.com', '--player=2'),
        ]);

        $this->assertSame(1, $this->tally($outcomes, 'linked'), json_encode($outcomes));
        $this->assertSame(60, (int) PromoCodeRedemption::query()->sum('amount_sen'));
    }

    public function test_one_customer_racing_an_event_promo_twice_gets_one_discount(): void
    {
        $catalog = $this->catalog();
        $this->eventPromo($this->primaryAffiliate());

        $outcomes = $this->race([
            $this->checkout($catalog, 'a', '--email=a@example.com', '--player=1'),
            $this->checkout($catalog, 'b', '--email=b@example.com', '--player=1'),
        ]);

        $this->assertSame(1, $this->tally($outcomes, 'linked'), json_encode($outcomes));
        $this->assertSame(1, PromoCodeRedemption::query()->count());
    }

    public function test_two_promos_racing_one_balance_never_hold_more_than_it(): void
    {
        $brand = $this->affiliateWithBalance(30_000, feeSen: 0);

        $outcomes = $this->race([$this->promo($brand, 'RACEA'), $this->promo($brand, 'RACEB')]);

        $this->assertSame([1, 1], [$this->tally($outcomes, 'created'), $this->tally($outcomes, 'refused')], json_encode($outcomes));
        $this->assertSame(1, EventPromo::query()->count());
    }

    public function test_a_payout_racing_a_new_promo_never_pays_out_the_held_money(): void
    {
        $brand = $this->affiliateWithBalance(30_000, feeSen: 0);
        // Earned last month, so it is payable now.
        LedgerEntry::query()->update(['created_at' => $this->midLastMonth()]);

        $outcomes = $this->race([
            $this->promo($brand, 'RACEA'),
            fn (string $file) => ['app:affiliate-payout-test-open', (string) $brand->id, $file],
        ]);

        $paid = (int) Withdrawal::query()->sum('amount');
        $held = app(AffiliateFunds::class)->heldSen($brand->id);
        $this->assertSame(30_000, app(LedgerService::class)->balance(LedgerOwnerType::Affiliate, $brand->id));
        $this->assertLessThanOrEqual(30_000, $paid + $held, json_encode($outcomes));
        $this->assertGreaterThan(0, $paid);
    }

    public function test_two_vouchers_racing_one_balance_never_take_more_than_it(): void
    {
        $brand = $this->affiliateWithBalance(30_000, feeSen: 0);
        $admin = AdminUser::factory()->superAdmin()->create();
        $voucher = fn (string $key) => fn (string $file) => ['app:affiliate-voucher-test-issue', (string) $brand->id, (string) $admin->id, '20000', $key, $file];

        $outcomes = $this->race([$voucher('voucher-race-a'), $voucher('voucher-race-b')]);
        $this->assertSame([1, 1], [$this->tally($outcomes, 'created'), $this->tally($outcomes, 'refused')], json_encode($outcomes));
        $this->assertSame(10_000, app(LedgerService::class)->balance(LedgerOwnerType::Affiliate, $brand->id));

        // The same form sent twice at once is one voucher, and no refusal.
        $twice = fn (string $file) => ['app:affiliate-voucher-test-issue', (string) $brand->id, (string) $admin->id, '8000', 'voucher-race-same', $file];
        $this->assertSame(['created', 'created'], $this->race([$twice, $twice]));
        $this->assertSame(2_000, app(LedgerService::class)->balance(LedgerOwnerType::Affiliate, $brand->id));
        $this->assertSame(2, Voucher::query()->count());
    }

    /** @return array{Game, Package} */
    private function catalog(): array
    {
        $supplier = Supplier::query()->create(['name' => 'Gamevion', 'slug' => 'gamevion', 'api_config' => [], 'currency' => 'MYR']);
        $game = Game::query()->create(['name' => 'Mobile Legends', 'slug' => 'mobile-legends-event-race', 'is_active' => true]);
        $package = Package::query()->create([
            'game_id' => $game->id, 'name' => '500 Diamonds', 'denomination' => 500, 'cost_price' => 1000, 'standard_selling_price' => 1200,
            'supplier_id' => $supplier->id, 'supplier_package_ref' => 'event-race',
        ]);

        return [$game, $package];
    }

    /** @param  array{Game, Package}  $catalog */
    private function checkout(array $catalog, string $key, string ...$options): \Closure
    {
        return fn (string $file) => [
            'app:checkout-test-initiate', (string) $this->primaryAffiliate()->id, (string) $catalog[0]->id, (string) $catalog[1]->id,
            '1000', '1200', '20', "idem-event-race-{$key}", $file, '--promo=XMAS5', ...$options,
        ];
    }

    private function promo(Affiliate $brand, string $code): \Closure
    {
        return fn (string $file) => ['app:event-promo-test-create', (string) $brand->id, $code, '20000', $file];
    }

    /** @param  list<string>  $outcomes */
    private function tally(array $outcomes, string $outcome): int
    {
        return \count(array_keys($outcomes, $outcome, true));
    }

    /**
     * @param  list<\Closure(string): list<string>>  $commands
     * @return list<string>
     */
    private function race(array $commands): array
    {
        $env = [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306',
            'DB_DATABASE' => 'kerox', 'DB_USERNAME' => 'kerox', 'DB_PASSWORD' => 'kerox', 'QUEUE_CONNECTION' => 'database',
        ];
        $files = array_map(fn () => tempnam(sys_get_temp_dir(), 'event_promo_race_'), $commands);
        $processes = array_map(fn ($command, $file) => Process::path(base_path())->env($env)->start([PHP_BINARY, 'artisan', ...$command($file)]), $commands, $files);
        array_map(fn ($process) => $process->wait(), $processes);

        return array_map(function (string $file) {
            $outcome = (string) file_get_contents($file);
            unlink($file);
            $this->assertStringNotContainsString('error:', $outcome);

            return $outcome;
        }, $files);
    }
}
