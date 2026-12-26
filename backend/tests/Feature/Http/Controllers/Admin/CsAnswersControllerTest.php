<?php

namespace Tests\Feature\Http\Controllers\Admin;

use App\Models\AdminUser;
use App\Models\CsBotDraft;
use App\Models\CsHandover;
use App\Models\CustomerNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** ADR-136 2026-12-26 addendum, PR 3: what the assistant answered, and the "wrong answer" mark. */
class CsAnswersControllerTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/cs-knowledge/answers';

    private function draft(array $extra = []): CsBotDraft
    {
        static $n = 0;
        $n++;

        return CsBotDraft::query()->create($extra + [
            'chat_hash' => str_pad('c', 64, '0'), 'last_message_id' => $n, 'first_message_id' => $n, 'question' => 'q', 'asked_at' => now(),
            'model' => 'claude-haiku-5-5', 'action' => 'reply', 'reply' => 'r', 'category' => 'payment',
        ]);
    }

    private function sent(string $status): int
    {
        static $n = 0;

        return CustomerNotification::query()->create(['session' => 'customer_support', 'event' => 'cs_reply', 'dedupe_key' => 'k'.$n++, 'phone' => '60123456789', 'message' => 'r', 'status' => $status])->id;
    }

    public function test_only_a_super_admin_reads_or_marks(): void
    {
        $draft = $this->draft();
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'admin']));

        $this->getJson(self::URL)->assertForbidden();
        $this->patchJson(self::URL."/{$draft->id}/wrong", ['wrong' => true])->assertForbidden();
    }

    public function test_each_answer_says_what_the_customer_got_and_can_be_marked_wrong(): void
    {
        Sanctum::actingAs($admin = AdminUser::factory()->create(['role' => 'super_admin']));
        $handover = CsHandover::query()->create(['chat_hash' => str_pad('c', 64, '0'), 'reason' => 'late', 'summary' => 's', 'opened_at' => now()]);
        $sent = $this->draft(['customer_notification_id' => $this->sent('sent')]);
        $this->draft(['customer_notification_id' => $this->sent('expired')]);
        $this->draft(['cs_handover_id' => $handover->id, 'category' => 'order_failed', 'action' => 'handover']);
        $this->draft();

        $this->assertSame(['nothing', 'handed_over', 'not_sent', 'sent'], $this->getJson(self::URL)->assertOk()->json('data.*.outcome'));
        $this->getJson(self::URL.'?show=answered')->assertJsonPath('meta.total', 2);
        $this->getJson(self::URL.'?show=handed_over&category=payment')->assertJsonPath('meta.total', 0);

        $this->patchJson(self::URL."/{$sent->id}/wrong", ['wrong' => true])->assertOk();
        $this->assertSame($admin->id, $sent->refresh()->marked_wrong_by);
        $page = $this->getJson(self::URL.'?show=wrong')->assertJsonPath('data.0.id', $sent->id);
        $this->assertSame(['category' => 'payment', 'answered' => 2, 'handed_over' => 0, 'wrong' => 1], collect($page->json('topics'))->firstWhere('category', 'payment'));

        $this->patchJson(self::URL."/{$sent->id}/wrong", ['wrong' => false])->assertOk();
        $this->assertNull($sent->refresh()->marked_wrong_at);
        $this->patchJson(self::URL."/{$sent->id}/wrong", [])->assertJsonValidationErrors('wrong');
    }
}
