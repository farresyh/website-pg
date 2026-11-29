<?php

namespace App\Services\Notification;

use App\Models\WhatsappContact;

/**
 * ADR-068 2026-11-29 addendum, decisions 1–5 and 14: one keyword a customer
 * sends to the CS number to opt in to one message purpose on one store
 * (Night Market, membership reminders). CustomerWhatsAppInboundService asks
 * each in turn, before its order-number lookup; the first that matches
 * handles the message: it records the consent and replies, or sends the one
 * invalid-opt-in reply.
 */
interface WhatsAppOptIn
{
    /** Does this text start with the keyword (anchored, any case)? */
    public function matches(string $text): bool;

    /** `$contact` is the sender, already remembered (a new sender is opted in for receipts too). */
    public function handleWhatsApp(string $text, WhatsappContact $contact, WhatsAppRecipient $to, string $messageId): void;
}
