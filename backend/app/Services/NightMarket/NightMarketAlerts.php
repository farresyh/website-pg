<?php

namespace App\Services\NightMarket;

use App\Jobs\SendNightMarketOpenEmailJob;
use App\Models\Affiliate;
use App\Models\AffiliateDomain;
use App\Models\NightMarketAlert;
use App\Models\PlatformSettings;
use App\Services\Affiliate\AffiliateDomainStatus;
use App\Services\Notification\CustomerNotificationService;
use App\Services\Notification\WhatsAppRecipient;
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
 * Every send goes through the existing seams: PlunkMailer (queued, one job
 * per email) and CustomerNotificationService → the paced WhatsAppOutbox,
 * never a burst.
 */
final class NightMarketAlerts
{
    public const KEYWORD = 'NIGHT MARKET ON';

    public function __construct(private readonly CustomerNotificationService $notifications) {}

    public function emailEnabled(Affiliate $brand, string $email): bool
    {
        return NightMarketAlert::query()->active()
            ->where('affiliate_id', $brand->id)
            ->where('channel', NightMarketAlert::CHANNEL_EMAIL)
            ->where('address', Str::lower($email))
            ->exists();
    }

    public function setEmail(Affiliate $brand, string $email, bool $on): void
    {
        $this->set($brand, NightMarketAlert::CHANNEL_EMAIL, Str::lower($email), NightMarketAlert::SOURCE_PAGE, $on);
    }

    /**
     * An inbound WhatsApp message. True when it was the opt-in keyword
     * (handled: consent recorded and confirmed, or ignored on a brand
     * without Night Market), false for any other text.
     */
    public function handleWhatsApp(string $text, ?string $phone, ?string $lidChat, string $messageId): bool
    {
        if (preg_match('/^\s*NIGHT\s+MARKET\s+ON\b\s*(\S*)/i', $text, $match) !== 1) {
            return false;
        }

        $brand = $this->brandForHost($match[1]);
        $to = $phone !== null ? WhatsAppRecipient::phone($phone) : new WhatsAppRecipient(null, $lidChat);

        if ($brand === null || ! $brand->nightMarketEnabledEffective()) {
            return true;
        }

        $this->set($brand, NightMarketAlert::CHANNEL_WHATSAPP, (string) ($phone ?? $lidChat), NightMarketAlert::SOURCE_MESSAGE, true);
        $this->notifications->nightMarketOptInReply($brand->id, $to, $messageId);

        return true;
    }

    /** STOP ends every Night Market WhatsApp opt-in of this sender, on every brand (decision 26). */
    public function stopWhatsApp(?string $phone, ?string $lidChat): void
    {
        $addresses = array_values(array_filter([$phone, $lidChat]));
        if ($addresses === []) {
            return;
        }

        NightMarketAlert::query()->active()
            ->where('channel', NightMarketAlert::CHANNEL_WHATSAPP)
            ->whereIn('address', $addresses)
            ->update(['opted_out_at' => now()]);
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
            NightMarketAlert::query()->active()->where('affiliate_id', $brand->id)->orderBy('id')
                ->each(function (NightMarketAlert $alert) use ($week, &$counts) {
                    if ($alert->channel === NightMarketAlert::CHANNEL_EMAIL) {
                        SendNightMarketOpenEmailJob::dispatch($alert->id, $week);
                        $counts['emails']++;

                        return;
                    }

                    $isChat = str_contains($alert->address, '@');
                    $this->notifications->nightMarketOpen(
                        $alert->affiliate_id,
                        $isChat ? new WhatsAppRecipient(null, $alert->address) : WhatsAppRecipient::phone($alert->address),
                        $week,
                    );
                    $counts['whatsapp']++;
                });
        }

        return $counts;
    }

    /** The brand a host names: a primary host, or an active custom domain. */
    public function brandForHost(string $host): ?Affiliate
    {
        $host = Str::lower(trim(preg_replace(['#^https?://#i', '#[/?].*$#', '#:\d+$#'], '', trim($host)) ?? ''));
        if ($host === '') {
            return null;
        }

        if (in_array($host, config('services.storefront.primary_hosts'), true)) {
            return Affiliate::primary();
        }

        return AffiliateDomain::query()
            ->where('hostname', $host)
            ->where('status', AffiliateDomainStatus::Active)
            ->first()?->affiliate;
    }

    private function set(Affiliate $brand, string $channel, string $address, string $source, bool $on): void
    {
        $existing = NightMarketAlert::query()
            ->where('affiliate_id', $brand->id)
            ->where('channel', $channel)
            ->where('address', $address)
            ->first();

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
            NightMarketAlert::query()->create([
                'affiliate_id' => $brand->id,
                'channel' => $channel,
                'address' => $address,
                'source' => $source,
                'opted_in_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            // A concurrent opt-in for the same address won.
        }
    }
}
