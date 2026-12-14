<?php

namespace App\Services\Membership;

use App\Models\Membership;
use App\Models\MessageSubscription;
use App\Models\PlatformSettings;
use App\Models\WhatsappContact;
use App\Services\Notification\CustomerNotificationService;
use App\Services\Notification\WhatsAppOptIn;
use App\Services\Notification\WhatsAppRecipient;
use App\Support\StorefrontHost;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * ADR-068 2026-11-29 addendum, decisions 1 and 6–8: a member opts in to the
 * WhatsApp renewal reminder by sending "MEMBER REMIND ON <store host>
 * <code>" to the CS number, from a button only the verified member sees
 * (the `/membership` dashboard, their receipt and H-3 emails). The code
 * names the membership; the host must be its store. One number per
 * membership: a new number replaces the old one. The code changes on every
 * opt-in, so a forwarded email cannot move the reminders to someone else.
 */
final class MembershipWhatsAppReminders implements WhatsAppOptIn
{
    public const KEYWORD = 'MEMBER REMIND ON';

    public function __construct(
        private readonly CustomerNotificationService $notifications,
        private readonly MembershipReminderService $reminders,
    ) {}

    public function matches(string $text): bool
    {
        return preg_match('/^\s*MEMBER\s+REMIND\s+ON\b/i', $text) === 1;
    }

    public function handleWhatsApp(string $text, WhatsappContact $contact, WhatsAppRecipient $to, string $messageId): void
    {
        preg_match('/^\s*MEMBER\s+REMIND\s+ON\b\s*(\S*)\s*(\S*)/i', $text, $match);
        $brand = StorefrontHost::resolve($match[1] ?? '')?->brand;
        $code = strtoupper($match[2] ?? '');

        $membership = $brand === null || $code === '' ? null : Membership::query()
            ->with(['affiliate', 'membershipPlan'])
            ->where('affiliate_id', $brand->id)
            ->where('whatsapp_opt_in_code', $code)
            ->first();

        if ($membership === null || ! $this->canOptIn($membership)) {
            $this->notifications->optInInvalid($brand?->id, $contact->id, $to, 'your membership page');

            return;
        }

        $this->subscribe($membership, $contact);
        $this->notifications->membershipOptInReply($membership, $to, $messageId);
    }

    /** The switch is on, the membership is still running, and its store takes renewals. */
    public function canOptIn(Membership $membership): bool
    {
        return PlatformSettings::current()->membership_whatsapp_reminders_enabled
            && $membership->expires_at?->isFuture() === true
            && $membership->membershipPlan !== null
            && $this->reminders->takesRenewals($membership->affiliate);
    }

    public function activeSubscription(Membership $membership): ?MessageSubscription
    {
        return $this->scope($membership)->active()->first();
    }

    /**
     * The opt-in for the member's own emails (receipt, H-3): a link, or with
     * `$links` false (ADR-116 2026-12-13 addendum) the number and message as
     * plain text. Empty when it should not show: opt-in not possible, already
     * on, or no OpenWA number to send it to (decision 13).
     *
     * @return array{whatsappUrl?: string, whatsappPhone?: string, whatsappText?: string}
     */
    public function optInFor(Membership $membership, bool $links): array
    {
        $phone = trim((string) config('services.openwa.cs_phone'));
        $digits = preg_replace('/\D/', '', $phone);
        $host = StorefrontHost::normalise($membership->affiliate?->canonicalOrigin());

        if ($digits === '' || $host === null || $membership->whatsapp_opt_in_code === null
            || ! $this->canOptIn($membership) || $this->activeSubscription($membership) !== null) {
            return [];
        }

        $text = self::KEYWORD." {$host} {$membership->whatsapp_opt_in_code}";

        return $links
            ? ['whatsappUrl' => "https://wa.me/{$digits}?text=".rawurlencode($text)]
            : ['whatsappPhone' => $phone, 'whatsappText' => $text];
    }

    /**
     * Under the membership's lock: every other number's opt-in ends, this
     * number's is (re)started, and the code changes.
     */
    private function subscribe(Membership $membership, WhatsappContact $contact): void
    {
        DB::transaction(function () use ($membership, $contact) {
            Membership::query()->whereKey($membership->id)->lockForUpdate()->first();

            $this->scope($membership)->active()->where('whatsapp_contact_id', '!=', $contact->id)->update(['opted_out_at' => now()]);

            $existing = $this->scope($membership)->where('whatsapp_contact_id', $contact->id)->first();

            if ($existing !== null) {
                if (! $existing->isActive()) {
                    $existing->update(['opted_out_at' => null, 'opted_in_at' => now(), 'source' => MessageSubscription::SOURCE_MESSAGE]);
                }
            } else {
                MessageSubscription::query()->create([
                    'purpose' => MessageSubscription::PURPOSE_MEMBERSHIP_REMINDER,
                    'affiliate_id' => $membership->affiliate_id,
                    'channel' => MessageSubscription::CHANNEL_WHATSAPP,
                    'whatsapp_contact_id' => $contact->id,
                    'subject_id' => $membership->id,
                    'source' => MessageSubscription::SOURCE_MESSAGE,
                    'opted_in_at' => now(),
                ]);
            }

            $membership->update(['whatsapp_opt_in_code' => Membership::newOptInCode()]);
        });
    }

    /** @return Builder<MessageSubscription> */
    private function scope(Membership $membership)
    {
        return MessageSubscription::query()
            ->where('purpose', MessageSubscription::PURPOSE_MEMBERSHIP_REMINDER)
            ->where('affiliate_id', $membership->affiliate_id)
            ->where('subject_id', $membership->id)
            ->where('channel', MessageSubscription::CHANNEL_WHATSAPP);
    }
}
