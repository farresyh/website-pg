<?php

namespace App\Services\CsAssistant;

use App\Models\CsAssistantSettings;
use App\Models\CsHandover;
use App\Models\CsMessage;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * ADR-136 decision 11's staff takeover, the one reading of it (2026-11-30
 * addendum, 4): a chat is under takeover when staff sent a message in it
 * within `takeover_hours` before the moment asked about, and have not given
 * the chat back since (2026-12-27 addendum). The assistant stays silent then
 * (CsChatRule).
 */
final class CsTakeover
{
    public static function at(string $chatHash, CarbonInterface $at): bool
    {
        return self::holding($at)->where('chat_hash', $chatHash)->exists();
    }

    /** @return Builder<CsMessage> the hashes of every chat under takeover now, for a `whereIn` */
    public static function chats(): Builder
    {
        return self::holding(now())->select('chat_hash');
    }

    /** @return Builder<CsMessage> the staff messages that keep the assistant out */
    private static function holding(CarbonInterface $at): Builder
    {
        return CsMessage::query()
            ->where('sender', CsMessage::SENDER_STAFF)
            ->whereBetween('sent_at', [$at->copy()->subHours(CsAssistantSettings::current()->takeover_hours), $at])
            // By the time it was sent, not stored: a message is recorded some seconds after staff typed it.
            ->whereNotExists(CsHandover::query()->selectRaw('1')
                ->whereColumn('cs_handovers.chat_hash', 'cs_messages.chat_hash')
                ->whereColumn('cs_handovers.returned_at', '>=', 'cs_messages.sent_at'));
    }
}
