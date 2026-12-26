<?php

namespace Tests\Feature\Http\Controllers\Admin;

use App\Models\AdminUser;
use App\Models\CsHandover;
use App\Models\CsMessage;
use App\Models\WhatsAppGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** ADR-136 2026-12-26 addendum, decisions 8 and 9: the waiting list and the CS Staff group, super_admin only. */
class CsHandoverControllerTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/cs-knowledge';

    private function handover(string $chat, array $extra = []): CsHandover
    {
        return CsHandover::query()->create($extra + ['chat_hash' => $chat, 'open_key' => $chat, 'reason' => 'late', 'summary' => 'q', 'opened_at' => now()]);
    }

    public function test_a_regular_admin_is_forbidden(): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'admin']));

        $this->getJson(self::BASE.'/handovers')->assertForbidden();
        $this->postJson(self::BASE.'/staff-groups', ['whatsapp_group_id' => 'g@g.us'])->assertForbidden();
        $this->postJson(self::BASE."/handovers/{$this->handover('a')->id}/give-back")->assertForbidden();
    }

    public function test_a_chat_staff_hold_is_listed_and_given_back_once(): void
    {
        Sanctum::actingAs(AdminUser::factory()->superAdmin()->create());
        $this->handover('a', ['open_key' => null, 'closed_at' => now()->subDays(2), 'closed_by' => 'staff']);
        $held = $this->handover('b', ['open_key' => null, 'closed_at' => now(), 'closed_by' => 'staff']);
        CsMessage::query()->create(['wa_message_id' => 'S', 'chat_hash' => 'b', 'direction' => 'out', 'sender' => 'staff', 'type' => 'text', 'body' => 'ok', 'source' => 'webhook', 'sent_at' => now()]);

        $this->assertSame([$held->id], $this->getJson(self::BASE.'/handovers?status=with_staff')->assertOk()->json('data.*.id'));

        $this->postJson(self::BASE."/handovers/{$held->id}/give-back")->assertOk();
        $this->postJson(self::BASE."/handovers/{$held->id}/give-back")->assertUnprocessable();
        $this->assertSame([], $this->getJson(self::BASE.'/handovers?status=with_staff')->json('data'));
    }

    public function test_waiting_chats_come_oldest_first_and_closed_ones_apart(): void
    {
        Sanctum::actingAs(AdminUser::factory()->superAdmin()->create());
        $new = $this->handover('a');
        $old = $this->handover('b', ['opened_at' => now()->subHour()]);
        $closed = $this->handover('c', ['open_key' => null, 'closed_at' => now(), 'closed_by' => 'staff']);

        $res = $this->getJson(self::BASE.'/handovers')->assertOk();
        $this->assertSame([$old->id, $new->id], $res->json('data.*.id'));
        $this->assertArrayNotHasKey('chat_hash', $res->json('data.0'));
        $this->assertSame([$closed->id], $this->getJson(self::BASE.'/handovers?status=closed')->json('data.*.id'));
    }

    public function test_the_support_team_has_one_active_group_and_never_takes_anothers(): void
    {
        Sanctum::actingAs(AdminUser::factory()->superAdmin()->create());
        $reseller = WhatsAppGroup::query()->create(['owner_type' => 'reseller', 'owner_id' => 9, 'whatsapp_group_id' => 'r@g.us']);

        $this->postJson(self::BASE.'/staff-groups', ['whatsapp_group_id' => 'r@g.us'])->assertUnprocessable();
        $id = $this->postJson(self::BASE.'/staff-groups', ['whatsapp_group_id' => 's1@g.us'])->assertCreated()->json('id');
        $this->postJson(self::BASE.'/staff-groups', ['whatsapp_group_id' => 's2@g.us'])->assertUnprocessable();
        $this->patchJson(self::BASE."/staff-groups/{$reseller->id}/status", ['is_active' => false])->assertNotFound();

        $this->patchJson(self::BASE."/staff-groups/{$id}/status", ['is_active' => false])->assertOk()->assertJsonPath('is_active', false);
        $this->postJson(self::BASE.'/staff-groups', ['whatsapp_group_id' => 's2@g.us'])->assertCreated();
        $this->getJson(self::BASE.'/staff-groups')->assertOk()->assertJsonCount(2)->assertJsonPath('0.whatsapp_group_id', 's2@g.us');
    }
}
