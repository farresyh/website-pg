<?php

namespace Tests\Feature\Http\Controllers\Middleware;

use App\Models\AdminUser;
use App\Models\FxQuote;
use App\Models\RegionSetting;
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
        FxQuote::query()->create([
            'currency' => 'SGD', 'local_per_myr' => '0.3107596386', 'source' => 'hitpay_probe', 'cross_check_rate' => '0.310852',
            'buffer_bps' => 50, 'valid_from' => now()->subHour(), 'valid_until' => now()->addHours(5),
        ]);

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
