<?php

namespace App\Services\Notification;

use App\Support\PhoneNumber;

/**
 * ADR-116 2026-11-01 addendum: who a customer message goes to. A normalised
 * phone when we have one (sent to `<phone>@c.us`), else the privacy-id chat
 * (`…@lid`) the customer wrote from. `chatId` is set only when there is no
 * phone, so a row's `chat_id ?? phone@c.us` is always the right address.
 */
final readonly class WhatsAppRecipient
{
    public function __construct(
        public ?string $phone,
        public ?string $chatId = null,
    ) {}

    public static function phone(?string $phone): self
    {
        return new self($phone);
    }

    /**
     * Who wrote an inbound direct message: the phone when WhatsApp gives one,
     * else the privacy-id chat it came from.
     *
     * @param  array<string, mixed>  $data  OpenWA `message.received` data
     */
    public static function ofSender(array $data): self
    {
        [$phone, $lidChat] = self::sender($data);

        return new self($phone, $phone === null ? $lidChat : null);
    }

    /**
     * The sender's phone and privacy-id chat, either or both. OpenWA gives
     * `from` as `<digits>@c.us`; for a privacy id (`@lid`) it adds a
     * best-effort `senderPhone` instead, often null for a stranger.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: ?string, 1: ?string}
     */
    public static function sender(array $data): array
    {
        $from = (string) ($data['from'] ?? $data['chatId'] ?? '');
        $phone = $data['senderPhone'] ?? null;

        if (! is_string($phone) && str_ends_with($from, '@c.us')) {
            $phone = substr($from, 0, -5);
        }

        return [
            PhoneNumber::international(is_string($phone) ? $phone : null),
            preg_match('/^\d+@lid$/', $from) === 1 ? $from : null,
        ];
    }

    /** The one value that tells two recipients apart, for a per-recipient dedupe key. */
    public function key(): ?string
    {
        return $this->phone ?? $this->chatId;
    }
}
