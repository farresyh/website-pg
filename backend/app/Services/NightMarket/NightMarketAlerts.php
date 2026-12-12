<?php

namespace App\Services\NightMarket;

use App\Jobs\SendNightMarketOpenEmailJob;
use App\Models\Affiliate;
use App\Models\MessageSubscription;
use App\Models\PlatformSettings;
use App\Models\WhatsappContact;
use App\Services\Notification\CustomerNotificationService;
use App\Services\Notification\WhatsAppOptIn;
use App\Services\Notification\WhatsAppRecipient;
use App\Support\StorefrontHost;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * ADR-141 decision 26 (item 187 PR 4b): the "tell me when it opens"
 * consent and the one message on Friday at 20:00 (Malaysia).
 *
 * - Email: asked on the Night Market page by a verified email; the email
 *   carries an unsubscribe link.
 * - WhatsApp: only a number that sent "NIGHT MARKET ON <brand host>" to the
 *   CS number, so the message is never a cold reachout from the shared,
 *   unofficial session (ADR-116 decision 5); STOP ends it with receipts.
 *
 * Both are `message_subscriptions` rows of purpose `night_market` (ADR-068
 * 2026-11-29 addendum; ADR-141 2026-11-29 addendum).
 *
 * Every send goes through the existing seams: TransactionalMailer (queued, one job
 * per email) and CustomerNotificationService → the paced WhatsAppOutbox,
 * never a burst.
 */
final class NightMarketAlerts implements WhatsAppOptIn
{
    public const KEYWORD = 'NIGHT MARKET ON';

    public function __construct(private readonly CustomerNotificationService $notifications) {}

    public function emailEnabled(Affiliate $brand, string $email): bool
    {
        return $this->scope($brand)->active()
            ->where('channel', MessageSubscription::CHANNEL_EMAIL)
            ->where('address', Str::lower($email))
            ->exists();
    }

    public function setEmail(Affiliate $brand, string $email, bool $on): void
    {
        $this->set($brand, MessageSubscription::CHANNEL_EMAIL, ['address' => Str::lower($email)], MessageSubscription::SOURCE_PAGE, $on);
    }

    /** Is this inbound text the opt-in keyword? Checked before the order-number lookup. */
    public function matches(string $text): bool
    {
        return preg_match('/^\s*NIGHT\s+MARKET\s+ON\b/i', $text) === 1;
    }

    /**
     * The keyword from a sender (already remembered as `$contact`): the
     * consent is recorded and confirmed, or, for an unknown host or a brand
     * without Night Market, one short reply says it didn't work.
     */
    public function handleWhatsApp(string $text, WhatsappContact $contact, WhatsAppRecipient $to, string $messageId): void
    {
        preg_match('/^\s*NIGHT\s+MARKET\s+ON\b\s*(\S*)/i', $text, $match);
        $brand = StorefrontHost::resolve($match[1] ?? '')?->brand;

        if ($brand === null || ! $brand->nightMarketEnabledEffective()) {
            $this->notifications->optInInvalid($brand?->id, $contact->id, $to, 'the Night Market page');

            return;
        }

        $this->set($brand, MessageSubscription::CHANNEL_WHATSAPP, ['whatsapp_contact_id' => $contact->id], MessageSubscription::SOURCE_MESSAGE, true);
        $this->notifications->nightMarketOptInReply($brand->id, $to, $messageId);
    }

    /**
     * Friday 20:00: one message per active opt-in on every brand with Night
     * Market on. Idempotent per brand, address and week (the outbox's
     * dedupe key; the email job checks the same key), so a rerun sends nothing new.
     *
     * @return array{emails: int, whatsapp: int}
     */
    public function notifyOpen(string $week): array
    {
        $settings = PlatformSettings::current();
        $counts = ['emails' => 0, 'whatsapp' => 0];

        $brands = Affiliate::query()->where('is_owned', true)->where('night_market_enabled', true)->get()
            ->filter(fn (Affiliate $brand) => $brand->nightMarketEnabledEffective($settings));

        foreach ($brands as $brand) {
            $this->scope($brand)->active()->with('whatsappContact')->orderBy('id')
                ->each(function (MessageSubscription $subscription) use ($week, &$counts) {
                    if ($subscription->channel === MessageSubscription::CHANNEL_EMAIL) {
                        SendNightMarketOpenEmailJob::dispatch($subscription->id, $week);
                        $counts['emails']++;

                        return;
                    }

                    $to = $subscription->recipient();
                    if ($to !== null) {
                        $this->notifications->nightMarketOpen($subscription, $to, $week);
                        $counts['whatsapp']++;
                    }
                });
        }

        return $counts;
    }

    /** @return Builder<MessageSubscription> */
    private function scope(Affiliate $brand)
    {
        return MessageSubscription::query()
            ->where('purpose', MessageSubscription::PURPOSE_NIGHT_MARKET)
            ->where('affiliate_id', $brand->id)
            ->where('subject_id', 0);
    }

    /** @param  array{address?: string, whatsapp_contact_id?: int}  $recipient */
    private function set(Affiliate $brand, string $channel, array $recipient, string $source, bool $on): void
    {
        $existing = $this->scope($brand)->where('channel', $channel)->where($recipient)->first();

        if ($existing !== null) {
            // A fresh opt-in records its own time and source; an opt-out keeps the history.
            $existing->update($on
                ? ['opted_out_at' => null, 'opted_in_at' => $existing->opted_out_at !== null ? now() : $existing->opted_in_at, 'source' => $source]
                : ['opted_out_at' => $existing->opted_out_at ?? now()]);

            return;
        }

        if (! $on) {
            return;
        }

        try {
            MessageSubscription::query()->create([
                'purpose' => MessageSubscription::PURPOSE_NIGHT_MARKET,
                'affiliate_id' => $brand->id,
                'channel' => $channel,
                ...$recipient,
                'subject_id' => 0,
                'source' => $source,
                'opted_in_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            // A concurrent opt-in for the same recipient won.
        }
    }
}
