<?php

namespace Tests\Feature\NightMarket;

use App\Models\AdminUser;
use App\Models\PlatformSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** ADR-141 decisions 13 and 18: the Night Market switch and price settings, behind step-up. */
class NightMarketPolicyTest extends TestCase
{
    use RefreshDatabase;

    private const BODY = [
        'night_market_enabled' => true,
        'night_market_min_cut_permille' => 600,
        'night_market_max_cut_permille' => 900,
        'night_market_combo_max_cut_permille' => 800,
        'night_market_min_profit_bps' => 150,
        'night_market_min_saving_sen' => 50,
        'night_market_alert_saving_sen' => 10000,
    ];

    public function test_it_is_off_by_default_with_the_grilled_numbers(): void
    {
        $settings = PlatformSettings::current();

        $this->assertFalse($settings->night_market_enabled);
        $this->assertSame([600, 900, 800, 150, 50, 10000], [
            $settings->night_market_min_cut_permille,
            $settings->night_market_max_cut_permille,
            $settings->night_market_combo_max_cut_permille,
            $settings->night_market_min_profit_bps,
            $settings->night_market_min_saving_sen,
            $settings->night_market_alert_saving_sen,
        ]);
    }

    public function test_a_stepped_up_super_admin_saves_it(): void
    {
        $this->actingAsSteppedUp(AdminUser::factory()->superAdmin()->create());

        $this->putJson('/api/settings/night-market-policy', ['night_market_min_profit_bps' => 200] + self::BODY)
            ->assertOk()
            ->assertJsonPath('night_market_enabled', true)
            ->assertJsonPath('night_market_min_profit_bps', 200);
    }

    public function test_it_refuses_a_zero_floor_and_an_inverted_range(): void
    {
        $this->actingAsSteppedUp(AdminUser::factory()->superAdmin()->create());

        $this->putJson('/api/settings/night-market-policy', ['night_market_min_profit_bps' => 0] + self::BODY)
            ->assertUnprocessable()->assertJsonValidationErrors('night_market_min_profit_bps');
        $this->putJson('/api/settings/night-market-policy', ['night_market_max_cut_permille' => 500] + self::BODY)
            ->assertUnprocessable()->assertJsonValidationErrors('night_market_max_cut_permille');
        $this->putJson('/api/settings/night-market-policy', ['night_market_combo_max_cut_permille' => 500] + self::BODY)
            ->assertUnprocessable()->assertJsonValidationErrors('night_market_combo_max_cut_permille');

        $this->assertFalse(PlatformSettings::current()->night_market_enabled);
    }
}
