<?php

namespace Tests\Concurrency;

use App\Models\Game;
use App\Models\NightMarketCard;
use App\Models\Order;
use App\Models\Package;
use App\Models\Supplier;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * ADR-141 decisions 11 and 15: a Night Market card is the fourth checkout
 * instrument, reserved under its lock. Raced in two genuinely separate
 * processes, the money invariants are: one card is paid for by one order,
 * and one player account gets one card per package per week whichever
 * email it came through. Never two reservations; no order holding a link
 * without its card.
 *
 * Requires: docker compose up -d (backend/docker-compose.yml)
 * Run with: php artisan test -c phpunit.concurrency.xml
 */
class NightMarketCardReserveConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public function test_two_checkouts_of_one_card_reserve_it_once(): void
    {
        ['game' => $game, 'package' => $package] = $this->catalog();
        $card = $this->card($game, $package, 'buyer@example.com');

        $outcomes = $this->race($game, $package, ["--card={$card->id}"], ["--card={$card->id}"]);

        $this->assertSame(1, collect($outcomes)->filter(fn ($o) => $o === 'linked')->count(), 'exactly one order gets the card');
        $this->assertSame(NightMarketCard::STATUS_RESERVED, $card->fresh()->status);
        $this->assertEveryLinkedOrderHoldsItsCard();
    }

    public function test_one_player_account_through_two_emails_gets_one_card_per_package(): void
    {
        ['game' => $game, 'package' => $package] = $this->catalog();
        $first = $this->card($game, $package, 'one@example.com');
        $second = $this->card($game, $package, 'two@example.com');

        // Same player id (123456) in both processes, two different emails and cards.
        $outcomes = $this->race($game, $package, ["--card={$first->id}", '--email=one@example.com'], ["--card={$second->id}", '--email=two@example.com']);

        $this->assertSame(1, collect($outcomes)->filter(fn ($o) => $o === 'linked')->count(), 'never two cards for one account and package');
        $this->assertSame(1, NightMarketCard::query()->where('status', NightMarketCard::STATUS_RESERVED)->count());
        $this->assertEveryLinkedOrderHoldsItsCard();
    }

    /** @return array{game: Game, package: Package} */
    private function catalog(): array
    {
        $supplier = Supplier::query()->create(['name' => 'Gamevion', 'slug' => 'gamevion', 'api_config' => [], 'currency' => 'MYR']);
        $game = Game::query()->create(['name' => 'Mobile Legends', 'slug' => 'mobile-legends-nm-race', 'is_active' => true]);
        $package = Package::query()->create([
            'game_id' => $game->id, 'name' => '86 Diamonds', 'denomination' => 86,
            'cost_price' => 2000, 'standard_selling_price' => 2300,
            'supplier_id' => $supplier->id, 'supplier_package_ref' => 'nm-race',
        ]);

        return ['game' => $game, 'package' => $package];
    }

    private function card(Game $game, Package $package, string $email): NightMarketCard
    {
        return NightMarketCard::query()->create([
            'affiliate_id' => $this->primaryAffiliate()->id,
            'email' => $email,
            'week_key' => '2026-11-27',
            'game_id' => $game->id,
            'package_id' => $package->id,
            'cut_permille' => 750,
        ]);
    }

    /** @return list<string> */
    private function race(Game $game, Package $package, array $optionsA, array $optionsB): array
    {
        $env = [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '3306',
            'DB_DATABASE' => 'kerox',
            'DB_USERNAME' => 'kerox',
            'DB_PASSWORD' => 'kerox',
            'QUEUE_CONNECTION' => 'database',
        ];

        $files = [tempnam(sys_get_temp_dir(), 'nm_race_a_'), tempnam(sys_get_temp_dir(), 'nm_race_b_')];
        $processes = [];
        foreach ([$optionsA, $optionsB] as $i => $options) {
            $processes[] = Process::path(base_path())->env($env)->start([
                PHP_BINARY, 'artisan', 'app:checkout-test-initiate',
                (string) $this->primaryAffiliate()->id, (string) $game->id, (string) $package->id,
                '2000', '2300', '15', "idem-nm-race-{$i}", $files[$i],
                ...$options,
            ]);
        }

        foreach ($processes as $process) {
            $process->wait();
        }

        $outcomes = [];
        foreach ($files as $file) {
            $outcome = (string) file_get_contents($file);
            unlink($file);
            $this->assertStringNotContainsString('error:', $outcome, "A process errored: {$outcome}");
            $outcomes[] = str_starts_with($outcome, 'checkout_closed') ? 'checkout_closed' : $outcome;
        }

        return $outcomes;
    }

    private function assertEveryLinkedOrderHoldsItsCard(): void
    {
        foreach (Order::query()->where('payment_status', 'pending')->whereNotNull('payment_ref')->get() as $order) {
            $this->assertTrue(
                NightMarketCard::query()->where('order_id', $order->id)->where('status', NightMarketCard::STATUS_RESERVED)->exists(),
                "{$order->order_number} has a link but holds no card",
            );
        }

        $failedIds = Order::query()->where('payment_status', 'failed')->pluck('id');
        $this->assertSame(0, NightMarketCard::query()->whereIn('order_id', $failedIds)->count(), 'a failed-closed order must hold no card');
    }
}
