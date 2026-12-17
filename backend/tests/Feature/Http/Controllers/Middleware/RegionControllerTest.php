<?php

namespace Tests\Feature\Http\Controllers\Middleware;

use App\Models\AdminUser;
use App\Models\FxQuote;
use App\Models\RegionSetting;
use App\Services\Region\Region;
use App\Services\Region\RegionClosedException;
use App\Services\Region\RegionPrice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** ADR-154 2026-12-13 quote addendum, decisions 2, 7 and 13. */
class RegionControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_lists_each_foreign_region_with_its_current_quote(): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));
        $this->publishSgQuote();

        $this->getJson('/api/middleware/regions')
            ->assertOk()
            ->assertJsonPath('regions.0.region', 'PH')
            ->assertJsonPath('regions.0.quote_source', 'off')
            ->assertJsonPath('regions.0.quote', null)
            ->assertJsonPath('regions.1.region', 'SG')
            ->assertJsonPath('regions.1.currency', 'SGD')
            ->assertJsonPath('regions.1.quote.local_per_myr', '0.3107596386')
            ->assertJsonCount(1, 'recent_quotes');
    }

    public function test_updates_a_regions_source_and_buffer(): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));

        $this->putJson('/api/middleware/regions/SG', ['quote_source' => 'hitpay_probe', 'buffer_bps' => 30])->assertOk();

        $this->assertSame('hitpay_probe', RegionSetting::find('SG')->quote_source);
        $this->assertSame(30, RegionSetting::find('SG')->buffer_bps);
    }

    /** 2026-12-17 pre-launch addendum, point 1: off closes checkout at once, not when the quote expires. */
    public function test_switching_a_region_off_ends_its_quote_at_once_and_on_again_restores_it(): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));
        $this->publishSgQuote();

        $this->putJson('/api/middleware/regions/SG', ['quote_source' => 'off', 'buffer_bps' => 50])
            ->assertOk()->assertJsonPath('regions.1.quote', null);
        $this->assertNull(FxQuote::current('SGD', now()));
        $this->assertThrows(fn () => RegionPrice::at(Region::SG, now()), RegionClosedException::class);

        $this->putJson('/api/middleware/regions/SG', ['quote_source' => 'hitpay_probe', 'buffer_bps' => 50])->assertOk();
        $this->assertNotNull(FxQuote::current('SGD', now()));
    }

    private function publishSgQuote(): void
    {
        RegionSetting::query()->whereKey('SG')->update(['quote_source' => 'hitpay_probe']);
        FxQuote::query()->create([
            'currency' => 'SGD', 'local_per_myr' => '0.3107596386', 'source' => 'hitpay_probe', 'cross_check_rate' => '0.310852',
            'buffer_bps' => 50, 'valid_from' => now()->subHour(), 'valid_until' => now()->addHours(5),
        ]);
    }

    public function test_refuses_an_unknown_source_a_buffer_out_of_range_and_an_unknown_region(): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));

        $this->putJson('/api/middleware/regions/SG', ['quote_source' => 'guess', 'buffer_bps' => 501])
            ->assertUnprocessable()->assertJsonValidationErrors(['quote_source', 'buffer_bps']);
        $this->putJson('/api/middleware/regions/MY', ['quote_source' => 'off', 'buffer_bps' => 50])->assertNotFound();
    }

    public function test_is_super_admin_only(): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'admin']));

        $this->getJson('/api/middleware/regions')->assertForbidden();
        $this->putJson('/api/middleware/regions/SG', ['quote_source' => 'off', 'buffer_bps' => 50])->assertForbidden();
    }
}
