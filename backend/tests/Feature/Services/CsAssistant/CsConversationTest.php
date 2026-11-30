<?php

namespace Tests\Feature\Services\CsAssistant;

use App\Models\CsMessage;
use App\Services\CsAssistant\CsConversation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** ADR-136 2026-11-30 addendum (7): the one split the drafter, judge and suggester read. */
class CsConversationTest extends TestCase
{
    use RefreshDatabase;

    private function msg(string $sender, string $at, string $body = 'x'): CsMessage
    {
        return CsMessage::query()->create([
            'wa_message_id' => Str::random(20), 'chat_hash' => str_pad('c', 64, '0'), 'direction' => $sender === 'customer' ? 'in' : 'out',
            'sender' => $sender, 'type' => 'text', 'body' => $body, 'source' => CsMessage::SOURCE_WEBHOOK, 'sent_at' => $at,
        ]);
    }

    public function test_turns_split_on_staff_replies_and_two_hour_gaps_and_skip_our_own_sends(): void
    {
        $a = $this->msg('customer', '2026-11-05 01:00:00');
        $b = $this->msg('customer', '2026-11-05 01:01:00');
        $this->msg('system', '2026-11-05 01:01:30');
        $s1 = $this->msg('staff', '2026-11-05 01:05:00');
        $c = $this->msg('customer', '2026-11-05 01:10:00');
        // Two hours of silence ends a question even with no staff reply between.
        $d = $this->msg('customer', '2026-11-05 03:11:00');
        // Staff past the answer window answer nothing and end the turn.
        $this->msg('staff', '2026-11-05 05:12:00');
        $e = $this->msg('customer', '2026-11-05 06:00:00');

        $turns = collect(CsConversation::turns(CsConversation::chat(str_pad('c', 64, '0'))))
            ->map(fn (array $t) => [array_map(fn ($m) => $m->id, $t['question']), array_map(fn ($m) => $m->id, $t['answer'])])
            ->all();

        $this->assertSame([[[$a->id, $b->id], [$s1->id]], [[$c->id], []], [[$d->id], []], [[$e->id], []]], $turns);
        $this->assertSame([$s1->id], array_map(fn ($m) => $m->id, CsConversation::turnEndingWith(CsConversation::chat(str_pad('c', 64, '0')), $b->id)['answer']));
        $this->assertNull(CsConversation::turnEndingWith(CsConversation::chat(str_pad('c', 64, '0')), $a->id));
    }
}
