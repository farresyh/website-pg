<?php

namespace App\Services\CsAssistant;

use App\Models\CsAssistantSettings;
use App\Models\CsMessage;
use Carbon\CarbonInterface;

/**
 * ADR-136 decision 11's staff takeover, the one reading of it (2026-11-30
 * addendum, 4): a chat is under takeover when staff sent a message in it
 * within `takeover_hours` before the moment asked about. Shadow drafts
 * nothing then, the Live gate does not count a draft asked then, and PR 4's
 * sender stays silent then.
 */
final class CsTakeover
{
    public static function at(string $chatHash, CarbonInterface $at): bool
    {
        return CsMessage::query()
            ->where('chat_hash', $chatHash)
            ->where('sender', CsMessage::SENDER_STAFF)
            ->whereBetween('sent_at', [$at->copy()->subHours(CsAssistantSettings::current()->takeover_hours), $at])
            ->exists();
    }
}
