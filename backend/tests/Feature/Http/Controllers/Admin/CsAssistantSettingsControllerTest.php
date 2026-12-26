<?php

namespace Tests\Feature\Http\Controllers\Admin;

use App\Models\AdminUser;
use App\Models\CsAssistantSettings;
use App\Models\PlatformSettings;
use App\Services\WhatsApp\WhatsAppGroupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** ADR-136 PR 3b: the CS Assistant settings API, super_admin only. */
class CsAssistantSettingsControllerTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/cs-knowledge';

    private function settings(array $overrides = []): array
    {
        return $overrides + [
            'mode' => 'shadow', 'categories_off' => [], 'picture_text' => 'nombor order?', 'answer_model' => 'claude-haiku-5-5',
            'reassure_minutes' => 15, 'handover_minutes' => 30, 'manual_handover_minutes' => 180, 'burst_wait_seconds' => 30, 'takeover_hours' => 12,
            'staff_opens_at' => '11:00', 'staff_closes_at' => '02:00', 'handover_remind_minutes' => 30, 'handover_give_up_hours' => 24,
            'handover_text_open' => 'ok', 'handover_text_closed' => 'ok {opens}',
            'daily_cost_cap_sen' => 1000,
        ];
    }

    public function test_an_admin_who_is_not_super_admin_is_refused(): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'admin']));

        $this->getJson(self::BASE.'/assistant-settings')->assertForbidden();
        $this->putJson(self::BASE.'/assistant-settings', $this->settings())->assertForbidden();
    }

    public function test_settings_start_off_and_save_with_their_editor(): void
    {
        $admin = AdminUser::factory()->create(['role' => 'super_admin']);
        Sanctum::actingAs($admin);

        $this->getJson(self::BASE.'/assistant-settings')->assertOk()
            ->assertJsonPath('data.mode', 'off')
            ->assertJsonPath('data.answer_model', 'claude-haiku-5-5');

        CsAssistantSettings::current()->update(['cost_cap_tripped_at' => now()]);
        $this->putJson(self::BASE.'/assistant-settings', $this->settings(['reassure_minutes' => 10]))->assertOk()
            ->assertJsonPath('data.mode', 'shadow')
            ->assertJsonPath('data.reassure_minutes', 10)
            ->assertJsonPath('data.cost_cap_tripped_at', null);

        $this->assertSame($admin->id, CsAssistantSettings::current()->updated_by);
    }

    public function test_unknown_values_and_bad_thresholds_are_rejected(): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));

        $this->putJson(self::BASE.'/assistant-settings', $this->settings(['mode' => 'loud']))->assertJsonValidationErrors('mode');
        $this->putJson(self::BASE.'/assistant-settings', $this->settings(['categories_off' => ['weather']]))->assertJsonValidationErrors('categories_off.0');
        $this->putJson(self::BASE.'/assistant-settings', $this->settings(['answer_model' => 'gpt-9']))->assertJsonValidationErrors('answer_model');
        $this->putJson(self::BASE.'/assistant-settings', $this->settings(['handover_minutes' => 10]))->assertJsonValidationErrors('handover_minutes');
    }

    public function test_live_needs_a_staff_group_a_key_and_sending_and_then_keeps_its_group(): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));
        $goLive = fn () => $this->putJson(self::BASE.'/assistant-settings', $this->settings(['mode' => 'live', 'categories_off' => ['partner']]));

        $goLive()->assertJsonValidationErrors(['mode' => 'Link the CS Staff WhatsApp group']);
        $group = app(WhatsAppGroupService::class)->linkCsStaff('staff@g.us');
        config(['services.anthropic.api_key' => null]);
        $goLive()->assertJsonValidationErrors(['mode' => 'ANTHROPIC_API_KEY']);
        config(['services.anthropic.api_key' => 'k']);
        PlatformSettings::current()->update(['whatsapp_notifications_enabled' => false]);
        $goLive()->assertJsonValidationErrors(['mode' => 'switched off']);
        PlatformSettings::current()->update(['whatsapp_notifications_enabled' => true]);
        $goLive()->assertOk()->assertJsonPath('data.mode', 'live')->assertJsonPath('data.categories_off', ['partner']);

        $status = self::BASE."/staff-groups/{$group->id}/status";
        $this->patchJson($status, ['is_active' => false])->assertJsonValidationErrors('whatsapp_group_id');
        $this->putJson(self::BASE.'/assistant-settings', $this->settings(['mode' => 'shadow']))->assertOk();
        $this->patchJson($status, ['is_active' => false])->assertOk();
    }

    public function test_the_takeover_period_is_a_panel_setting_within_bounds(): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));

        $this->putJson(self::BASE.'/assistant-settings', $this->settings(['takeover_hours' => 0]))->assertUnprocessable();
        $this->putJson(self::BASE.'/assistant-settings', $this->settings(['takeover_hours' => 24]))->assertOk()->assertJsonPath('data.takeover_hours', 24);
    }

    public function test_staff_hours_must_be_two_different_times(): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));

        $this->putJson(self::BASE.'/assistant-settings', $this->settings(['staff_opens_at' => '25:00']))->assertJsonValidationErrors('staff_opens_at');
        $this->putJson(self::BASE.'/assistant-settings', $this->settings(['staff_closes_at' => '11:00']))->assertJsonValidationErrors('staff_closes_at');
        $this->putJson(self::BASE.'/assistant-settings', $this->settings(['staff_closes_at' => '01:00']))->assertOk()->assertJsonPath('data.staff_closes_at', '01:00');
    }
}
