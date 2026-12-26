<?php

namespace App\Services\CsAssistant;

use App\Models\CsMessage;
use Illuminate\Support\Collection;

/**
 * ADR-136 decision 21 and the 2026-12-26 addendum, decision 11: what a
 * customer's run of messages is, decided by code before any model is asked.
 */
enum CsBurst
{
    /** Words to answer. */
    case Question;

    /** Only an order number: the status card (ADR-116) already answered it. */
    case OrderNumber;

    /** A screenshot, video or file with no words. */
    case Picture;

    /** A voice note: nobody but staff can hear it. */
    case Voice;

    /** Nothing to answer: a sticker, or what the inbound service answers itself. */
    case Nothing;

    /**
     * Messages CustomerWhatsAppInboundService already answers by itself (ADR-116):
     * STOP / START, and the storefront's prefilled "Notify Me" and "Send
     * Receipt" texts (`OrderStatusTracker.tsx`), seen here with the order
     * number masked. Prod drafted 32 of these by 2026-11-21.
     */
    private const AUTO_ANSWERED = '/^(stop|start|salam, saya nak (terima update|resit) order \[ORDER\] di whatsapp\.)$/iu';

    private const PICTURES = ['image', 'video', 'document'];

    private const VOICE = ['voice', 'audio'];

    /** @param  Collection<int, CsMessage>  $burst */
    public static function of(Collection $burst): self
    {
        $texts = $burst->pluck('body')->filter(fn (?string $body) => filled($body) && preg_match(self::AUTO_ANSWERED, trim($body)) !== 1);
        $silent = $burst->filter(fn (CsMessage $m) => blank($m->body))->pluck('type');

        return match (true) {
            $texts->contains(fn (string $body) => trim((string) preg_replace('/\[ORDER\]|[\s\p{P}]+/u', '', $body)) !== '') => self::Question,
            $texts->contains(fn (string $body) => str_contains($body, '[ORDER]')) => self::OrderNumber,
            $silent->intersect(self::VOICE)->isNotEmpty() => self::Voice,
            $silent->intersect(self::PICTURES)->isNotEmpty() => self::Picture,
            default => self::Nothing,
        };
    }
}
