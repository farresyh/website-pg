<?php

namespace App\Services\CsAssistant;

use App\Models\CsBotDraft;
use App\Models\CsIgnoredChat;
use App\Models\CsKnowledgeSuggestion;
use App\Models\CsMessage;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * ADR-136 decision 10, PR 2 (no AI, 2026-11-04 addendum): turns finished CS
 * conversations into pending knowledge suggestions, one per CsConversation
 * turn that staff answered in text. Re-runnable: one suggestion per question
 * (its first message id).
 */
final class CsKnowledgeSuggester
{
    /** A chat is finished when nothing was said in it for this long. */
    public const QUIET_HOURS = 6;

    /**
     * 2026-11-30 addendum (7): only chats with a message this recent are read,
     * so a change to how a chat is split never re-creates suggestions for old
     * chats, and the nightly scan stops growing with history.
     */
    public const RECENT_DAYS = 7;

    /** Returns how many suggestions were added. */
    public function run(CarbonInterface $now): int
    {
        $ignored = CsIgnoredChat::query()->pluck('chat_hash')->flip();
        $added = 0;

        $chats = CsMessage::query()
            ->selectRaw('chat_hash, max(sent_at) as last_at')
            ->groupBy('chat_hash')
            ->havingRaw('max(sent_at) <= ?', [$now->subHours(self::QUIET_HOURS)])
            ->havingRaw('max(sent_at) >= ?', [$now->subDays(self::RECENT_DAYS)])
            ->pluck('chat_hash');

        foreach ($chats as $chat) {
            if ($ignored->has($chat)) {
                continue;
            }

            $messages = CsConversation::chat($chat);
            if (CsConversation::isOutreach($messages)) {
                continue;
            }

            foreach (CsConversation::turns($messages, CsBotDraft::query()->where('chat_hash', $chat)->answered()->pluck('last_message_id')->all()) as $turn) {
                if (collect($turn['answer'])->contains(fn (CsMessage $m) => filled($m->body))) {
                    $added += $this->store($chat, $turn['question'], $turn['answer'], $messages) ? 1 : 0;
                }
            }
        }

        return $added;
    }

    /**
     * @param  list<CsMessage>  $question
     * @param  list<CsMessage>  $answer
     * @param  Collection<int, CsMessage>  $chat
     */
    private function store(string $chatHash, array $question, array $answer, Collection $chat): bool
    {
        $orderNumbers = collect([...$question, ...$answer])->flatMap(fn (CsMessage $m) => $m->order_numbers ?? [])->unique()->values()->all();

        $suggestion = CsKnowledgeSuggestion::query()->firstOrCreate(
            ['first_message_id' => $question[0]->id],
            [
                'chat_hash' => $chatHash,
                'question' => collect($question)->map(fn (CsMessage $m) => filled($m->body) ? $m->body : "[{$m->type}]")->implode("\n"),
                'answer' => collect($answer)->filter(fn (CsMessage $m) => filled($m->body))->pluck('body')->implode("\n"),
                'order_numbers' => $orderNumbers ?: null,
                'affiliate_id' => CsChatContext::brand($orderNumbers, $chat, $question[0]),
                'asked_at' => $question[0]->sent_at,
                'status' => CsKnowledgeSuggestion::STATUS_PENDING,
            ],
        );

        return $suggestion->wasRecentlyCreated;
    }
}
