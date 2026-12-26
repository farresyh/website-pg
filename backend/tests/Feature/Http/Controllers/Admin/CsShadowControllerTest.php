<?php

namespace Tests\Feature\Http\Controllers\Admin;

use App\Models\AdminUser;
use App\Models\CsAssistantSettings;
use App\Models\CsBotDraft;
use App\Models\CsMessage;
use App\Models\PlatformSettings;
use App\Services\WhatsApp\WhatsAppGroupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** ADR-136 PR 3b: the CS Assistant settings and Shadow review API, super_admin only. */
class CsShadowControllerTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/cs-knowledge';

    private function settings(array $overrides = []): array
    {
        return $overrides + [
            'mode' => 'shadow', 'categories_off' => [], 'picture_text' => 'nombor order?', 'answer_model' => 'claude-haiku-5-5', 'judge_model' => 'claude-sonnet-5-5',
            'reassure_minutes' => 15, 'handover_minutes' => 30, 'manual_handover_minutes' => 180, 'burst_wait_seconds' => 30, 'takeover_hours' => 12,
            'staff_opens_at' => '11:00', 'staff_closes_at' => '02:00', 'handover_remind_minutes' => 30, 'handover_give_up_hours' => 24,
            'handover_text_open' => 'ok', 'handover_text_closed' => 'ok {opens}',
            'daily_cost_cap_sen' => 1000, 'live_min_drafts' => 20, 'live_min_accuracy_pct' => 90, 'live_handover_window_days' => 7,
        ];
    }

    private function draft(string $category, ?string $grade, array $extra = []): CsBotDraft
    {
        static $n = 0;
        $n++;

        return CsBotDraft::query()->create($extra + [
            'chat_hash' => str_pad('c', 64, '0'), 'last_message_id' => $n, 'first_message_id' => $n, 'question' => 'q', 'asked_at' => now(),
            'model' => 'claude-haiku-5-5', 'action' => 'reply', 'reply' => 'r', 'category' => $category, 'grade' => $grade,
            'judged_at' => $grade === null ? null : now(),
        ]);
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
            ->assertJsonPath('data.answer_model', 'claude-haiku-5-5')
            ->assertJsonPath('data.judge_model', 'claude-sonnet-5-5');

        CsAssistantSettings::current()->update(['cost_cap_tripped_at' => now()]);
        $this->putJson(self::BASE.'/assistant-settings', $this->settings(['reassure_minutes' => 10]))->assertOk()
            ->assertJsonPath('data.mode', 'shadow')
            ->assertJsonPath('data.reassure_minutes', 10)
            ->assertJsonPath('data.cost_cap_tripped_at', null);

        $this->assertSame($admin->id, CsAssistantSettings::current()->updated_by);
    }

    public function test_a_self_grading_judge_and_bad_thresholds_are_rejected(): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));

        $this->putJson(self::BASE.'/assistant-settings', $this->settings(['mode' => 'loud']))->assertJsonValidationErrors('mode');
        $this->putJson(self::BASE.'/assistant-settings', $this->settings(['categories_off' => ['weather']]))->assertJsonValidationErrors('categories_off.0');
        $this->putJson(self::BASE.'/assistant-settings', $this->settings(['judge_model' => 'claude-haiku-5-5']))->assertJsonValidationErrors('judge_model');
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

    public function test_an_admin_grade_overrules_the_judge_and_filters_by_it(): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));
        $draft = $this->draft('payment', 'different');

        $this->patchJson(self::BASE."/shadow-drafts/{$draft->id}/grade", ['grade' => 'same'])->assertOk()->assertJsonPath('final_grade', 'same');
        $this->getJson(self::BASE.'/shadow-drafts?grade=same')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.final_grade', 'same');
        $this->getJson(self::BASE.'/shadow-drafts?grade=different')->assertOk()->assertJsonPath('meta.total', 0);

        $this->patchJson(self::BASE."/shadow-drafts/{$draft->id}/grade", ['grade' => null])->assertOk()->assertJsonPath('final_grade', 'different');
        $this->patchJson(self::BASE."/shadow-drafts/{$draft->id}/grade", ['grade' => 'great'])->assertJsonValidationErrors('grade');
    }

    public function test_a_category_is_ready_only_past_every_threshold(): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));
        CsAssistantSettings::current()->update(['live_min_drafts' => 3, 'live_min_accuracy_pct' => 66]);

        foreach (['same', 'partly', 'different'] as $g) {
            $this->draft('payment', $g);
        }
        foreach (['same', 'same', 'should_have_handed_over'] as $g) {
            $this->draft('voucher_promo', $g);
        }
        $this->draft('price_package', 'same');
        $this->draft('price_package', 'unclear');

        $rows = collect($this->getJson(self::BASE.'/shadow-accuracy')->assertOk()->json('data'))->keyBy('category');

        $this->assertSame(['graded' => 3, 'right' => 2, 'accuracy_pct' => 66, 'ready' => true], collect($rows['payment'])->only(['graded', 'right', 'accuracy_pct', 'ready'])->all());
        $this->assertFalse($rows['voucher_promo']['ready'], 'one should-have-handed-over blocks it');
        $this->assertSame(1, $rows['price_package']['graded'], 'unclear is not counted');
        $this->assertFalse($rows['price_package']['ready']);
    }

    public function test_a_should_have_handed_over_blocks_only_inside_the_window_while_accuracy_stays_all_time(): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));
        CsAssistantSettings::current()->update(['live_min_drafts' => 4, 'live_min_accuracy_pct' => 75, 'live_handover_window_days' => 7]);

        // ADR-136 2026-11-23 addendum: D134's kind of miss, made before its fix, 9 days ago.
        $this->draft('order_failed', 'should_have_handed_over', ['asked_at' => now()->subDays(9)]);
        foreach (range(1, 3) as $i) {
            $this->draft('order_failed', 'same');
        }
        // The same miss 6 days ago still blocks.
        $this->draft('payment', 'should_have_handed_over', ['asked_at' => now()->subDays(6)]);
        foreach (range(1, 3) as $i) {
            $this->draft('payment', 'same');
        }

        $rows = collect($this->getJson(self::BASE.'/shadow-accuracy')->assertOk()->json('data'))->keyBy('category');

        $this->assertSame(
            ['graded' => 4, 'accuracy_pct' => 75, 'should_have_handed_over' => 1, 'should_have_handed_over_recent' => 0, 'ready' => true],
            collect($rows['order_failed'])->only(['graded', 'accuracy_pct', 'should_have_handed_over', 'should_have_handed_over_recent', 'ready'])->all(),
            'the old miss still counts against accuracy and stays in the all-time count, but no longer blocks',
        );
        $this->assertSame(1, $rows['payment']['should_have_handed_over_recent']);
        $this->assertFalse($rows['payment']['ready']);

        // An admin overrule of the grade is what counts, as before.
        CsBotDraft::query()->where('category', 'payment')->where('grade', 'should_have_handed_over')->update(['admin_grade' => 'partly']);
        $this->assertTrue(collect($this->getJson(self::BASE.'/shadow-accuracy')->json('data'))->firstWhere('category', 'payment')['ready']);
    }

    public function test_the_window_is_a_panel_setting_within_bounds(): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));

        $this->putJson(self::BASE.'/assistant-settings', $this->settings(['live_handover_window_days' => 0]))->assertUnprocessable();
        $this->putJson(self::BASE.'/assistant-settings', $this->settings(['live_handover_window_days' => 14]))->assertOk()->assertJsonPath('data.live_handover_window_days', 14);
    }

    public function test_the_gate_counts_only_drafts_live_would_have_sent_and_keeps_knowledge_gaps_apart(): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));
        CsAssistantSettings::current()->update(['live_min_drafts' => 2, 'live_min_accuracy_pct' => 100, 'live_handover_window_days' => 7, 'takeover_hours' => 12]);
        $staffChat = str_pad('staff', 64, '0');
        CsMessage::query()->create(['wa_message_id' => 'w1', 'chat_hash' => $staffChat, 'direction' => 'out', 'sender' => 'staff', 'type' => 'text', 'body' => 'kita check', 'source' => 'webhook', 'sent_at' => now()->subHours(2)]);

        $this->draft('other', 'same');
        $this->draft('other', 'same');
        // Asked while staff had the chat: Live would have been silent (2026-11-30 addendum, 4).
        $this->draft('other', 'different', ['chat_hash' => $staffChat, 'asked_at' => now()->subHour()]);
        // A knowledge gap is not a wrong answer (5); "should have answered" is.
        $this->draft('other', 'knowledge_gap', ['action' => 'handover', 'handover_reason' => 'no_knowledge']);
        $this->draft('how_to_buy', 'same');
        $this->draft('how_to_buy', 'should_have_answered', ['action' => 'handover', 'handover_reason' => 'no_knowledge']);

        $rows = collect($this->getJson(self::BASE.'/shadow-accuracy')->assertOk()->json('data'))->keyBy('category');

        $this->assertSame(['graded' => 2, 'right' => 2, 'knowledge_gaps' => 1, 'ready' => true], collect($rows['other'])->only(['graded', 'right', 'knowledge_gaps', 'ready'])->all());
        $this->assertSame(['graded' => 2, 'right' => 1, 'ready' => false], collect($rows['how_to_buy'])->only(['graded', 'right', 'ready'])->all());
    }

    public function test_a_guard_hit_blocks_only_inside_the_window(): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));
        CsAssistantSettings::current()->update(['live_min_drafts' => 2, 'live_min_accuracy_pct' => 50, 'live_handover_window_days' => 7]);

        $this->draft('partner', 'correct_handover', ['action' => 'handover', 'handover_reason' => 'guard', 'violations' => ['link: docs.example'], 'asked_at' => now()->subDays(9)]);
        $this->draft('partner', 'same');
        $this->draft('payment', 'correct_handover', ['action' => 'handover', 'handover_reason' => 'guard', 'violations' => ['word: untung'], 'asked_at' => now()->subDays(2)]);
        $this->draft('payment', 'same');

        $rows = collect($this->getJson(self::BASE.'/shadow-accuracy')->assertOk()->json('data'))->keyBy('category');

        $this->assertSame([0, true], [$rows['partner']['guard_hits'], $rows['partner']['ready']]);
        $this->assertSame([1, false], [$rows['payment']['guard_hits'], $rows['payment']['ready']]);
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
