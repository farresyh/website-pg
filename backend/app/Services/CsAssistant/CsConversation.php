<?php

namespace App\Services\CsAssistant;

use App\Models\CsMessage;
use Illuminate\Support\Collection;

/**
 * ADR-136 decisions 16, 18 and 22, and the 2026-11-30 addendum (7): the one
 * way a CS chat is split into turns, read by the responder (the burst it
 * answers), the judge (staff's answer to that burst) and the nightly
 * suggester (question and answer pairs).
 *
 * A turn's question is a run of customer messages; a gap of two hours ends it.
 * Its answer is the staff messages that follow within two hours of the last
 * question message, until the customer writes again. Our own sends (receipts,
 * the status card) are skipped, but a question the assistant answered is
 * closed: what the customer writes next is a new one (2026-12-26 addendum).
 */
final class CsConversation
{
    public const GAP_MINUTES = 120;

    public const ANSWER_WINDOW_MINUTES = 120;

    /**
     * @param  Collection<int, CsMessage>  $chat  one chat, oldest first
     * @param  list<int>  $answered  ids of the messages the assistant's answers were for
     * @return list<array{question: list<CsMessage>, answer: list<CsMessage>}>
     */
    public static function turns(Collection $chat, array $answered = []): array
    {
        $turns = [];
        $question = [];
        $answer = [];
        $close = function () use (&$turns, &$question, &$answer) {
            if ($question !== []) {
                $turns[] = ['question' => $question, 'answer' => $answer];
            }
            $question = [];
            $answer = [];
        };

        foreach ($chat as $m) {
            if ($m->sender === CsMessage::SENDER_SYSTEM) {
                continue;
            }

            $asked = end($question);

            if ($m->sender === CsMessage::SENDER_CUSTOMER) {
                if ($answer !== [] || ($asked !== false && $m->sent_at->gt($asked->sent_at->copy()->addMinutes(self::GAP_MINUTES)))) {
                    $close();
                }
                $question[] = $m;
                if (in_array($m->id, $answered, true)) {
                    $close();
                }

                continue;
            }

            // Staff: an answer inside the window, else the end of the turn.
            if ($asked !== false && $m->sent_at->lte($asked->sent_at->copy()->addMinutes(self::ANSWER_WINDOW_MINUTES))) {
                $answer[] = $m;
            } else {
                $close();
            }
        }
        $close();

        return $turns;
    }

    /**
     * The turn whose question ends with this message, or null.
     *
     * @param  Collection<int, CsMessage>  $chat
     * @param  list<int>  $answered
     * @return array{question: list<CsMessage>, answer: list<CsMessage>}|null
     */
    public static function turnEndingWith(Collection $chat, int $messageId, array $answered = []): ?array
    {
        foreach (self::turns($chat, $answered) as $turn) {
            if (end($turn['question'])->id === $messageId) {
                return $turn;
            }
        }

        return null;
    }

    /** Decision 16: a chat staff started is outreach, not a customer's question. */
    public static function isOutreach(Collection $chat): bool
    {
        return $chat->firstWhere('sender', '!=', CsMessage::SENDER_SYSTEM)?->sender !== CsMessage::SENDER_CUSTOMER;
    }

    /** @return Collection<int, CsMessage> oldest first */
    public static function chat(string $chatHash): Collection
    {
        return CsMessage::query()->where('chat_hash', $chatHash)->orderBy('sent_at')->orderBy('id')->get();
    }
}
