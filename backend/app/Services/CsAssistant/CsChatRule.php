<?php

namespace App\Services\CsAssistant;

use App\Models\CsAssistantSettings;
use App\Models\CsBotDraft;
use App\Models\CsHandover;
use App\Models\CsMessage;
use App\Models\CustomerNotification;

/**
 * ADR-136 2026-12-26 addendum, decision 4: whether the assistant may speak in
 * a chat. Read before the model is asked, again before acting on its answer,
 * and again when the message leaves the queue, so a staff reply, a newer
 * customer message or the Off switch wins at every step.
 */
final class CsChatRule
{
    /** The chat waits for its answer to this message, and nobody else has it. */
    public static function isOurs(CsMessage $last): bool
    {
        return ! CsTakeover::at($last->chat_hash, now())
            && ! CsHandover::query()->where('open_key', $last->chat_hash)->exists()
            && ! self::customerWroteAfter($last);
    }

    /** Send time: an answer still has to be allowed, a handover text always goes. */
    public static function stillWanted(CustomerNotification $notification): bool
    {
        $draft = CsBotDraft::query()->where('customer_notification_id', $notification->id)->first();
        if ($draft === null) {
            return true;
        }

        $settings = CsAssistantSettings::current();
        $last = CsMessage::query()->find($draft->last_message_id);

        return $settings->live() && $settings->answers($draft->category) && $last !== null && self::isOurs($last);
    }

    /** Decision 22: the newest message answers for the whole burst (it has its own job). */
    private static function customerWroteAfter(CsMessage $last): bool
    {
        return CsMessage::query()
            ->where('chat_hash', $last->chat_hash)
            ->where('sender', CsMessage::SENDER_CUSTOMER)
            ->where(fn ($q) => $q->where('sent_at', '>', $last->sent_at)
                ->orWhere(fn ($q) => $q->where('sent_at', $last->sent_at)->where('id', '>', $last->id)))
            ->exists();
    }
}
