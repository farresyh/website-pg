<?php

namespace Tests\Feature\Console;

use App\Models\DeactivationLog;
use App\Models\Game;
use App\Models\Package;
use App\Models\PackageReactivationLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** ADR-147 decision 19: package on/off history is kept 180 days. */
class PruneSyncLogsCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_rows_older_than_180_days_go_and_newer_ones_stay(): void
    {
        $game = Game::query()->create(['name' => 'MLBB', 'slug' => 'mlbb']);
        $package = Package::query()->create(['game_id' => $game->id, 'name' => '14', 'cost_price' => 1, 'standard_selling_price' => 1]);
        foreach ([181, 179] as $days) {
            DeactivationLog::query()->forceCreate(['package_id' => $package->id, 'code' => 'supplier_sync', 'created_at' => now()->subDays($days)]);
            PackageReactivationLog::query()->forceCreate(['package_id' => $package->id, 'trigger' => 'supplier_confirmed', 'created_at' => now()->subDays($days)]);
        }

        $this->artisan('app:prune-sync-logs')->assertSuccessful();

        $this->assertSame(1, DeactivationLog::query()->count());
        $this->assertSame(1, PackageReactivationLog::query()->count());
    }
}
