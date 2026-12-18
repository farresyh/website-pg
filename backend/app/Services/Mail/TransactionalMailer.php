<?php

namespace App\Services\Mail;

use App\Jobs\AlertEmailFallbackJob;
use App\Models\Affiliate;
use App\Models\PlatformSettings;
use App\Support\BrandIdentity;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Every transactional email the platform sends goes through here: the
 * membership OTP, customer receipts, partner and admin mail (ADR-027's
 * 2026-08-29 addendum, decisions 27/29). Since its 2026-12-19 addendum
 * two providers sit behind this one seam: Plunk first, Resend as the
 * fallback. No caller knows there are two.
 */
final class TransactionalMailer
{
    /** Decision 3: how long Plunk is skipped after a provider-level failure. */
    public const PRIMARY_SKIP_SECONDS = 600;

    public const PRIMARY_SKIP_CACHE_KEY = 'mail:primary-skipped';

    /** Decision 3: answers about the provider, not about one request. */
    private const PROVIDER_LEVEL_STATUSES = [401, 403, 429];

    public function __construct(
        private readonly MailProvider $primary,
        private readonly MailProvider $fallback,
        private readonly string $fromEmail,
        private readonly string $fromName,
    ) {}

    public function sendOtpEmail(string $to, string $code, ?Affiliate $affiliate = null): void
    {
        $branding = $this->brandingFor($affiliate);

        // The code and the brand in the subject: the form Gmail recognises and trusts for a one-time code.
        $this->sendView(
            $to,
            "{$code} is your {$branding['storeName']} verification code",
            'emails.membership-otp',
            ['code' => $code, ...$branding],
            $branding['storeName'],
        );
    }

    /**
     * The brand an email carries: name, logo, and the storefront origin
     * the header and buttons link to (`BrandIdentity`, ADR-068 2026-10-13
     * addendum decision 13). A null affiliate gets the platform brand.
     *
     * `links`: whether the email may link to the brand's storefront at all.
     * Every brand email passes it to the layout and its templates, and a
     * template without it shows no link.
     *
     * @return array{storeName: string, logoUrl: ?string, storeUrl: string, links: bool}
     */
    public function brandingFor(?Affiliate $affiliate): array
    {
        $brand = BrandIdentity::of($affiliate?->id);

        return [
            'storeName' => $brand->name,
            // The PNG on a white circle where it exists (ADR-116 2026-12-06 fourth addendum).
            'logoUrl' => $brand->emailLogoUrl ?? $brand->logoUrl,
            'storeUrl' => $brand->origin,
            'links' => $this->sendsFromDomainOf($brand->host()),
        ];
    }

    /**
     * ADR-116 2026-12-13 addendum: an email in a brand's name links to that
     * brand only when it is sent from the brand's own domain (the host is
     * the sender's domain or under it). Otherwise the display name, the
     * sending domain and the link domain differ, the shape of a phishing
     * email (the Plunk flag, 2026-12-12). Ownership does not matter.
     */
    private function sendsFromDomainOf(string $host): bool
    {
        $domain = strtolower((string) substr(strrchr($this->fromEmail, '@') ?: '', 1));
        $host = strtolower($host);

        return $domain !== '' && ($host === $domain || str_ends_with($host, '.'.$domain));
    }

    /**
     * The transactional-send primitive. Every feature-specific email formats
     * its own subject/body and calls this.
     *
     * `$fromName`: a customer email passes its brand's name (ADR-116
     * 2026-12-06 addendum, decision 7); partner and admin email leave it
     * null and go out as the configured "PekanGame".
     *
     * `$idempotencyKey`: each provider sends a request carrying a key at
     * most once per 24 hours, and a reuse can answer 409. So with a key, 409
     * means "already accepted" and is not a failure (ADR-116 2026-12-06
     * second addendum, A). The two providers do not share key spaces.
     *
     * Any failure of Plunk sends the same email through Resend at once
     * (ADR-027 2026-12-19 addendum, decision 2); a timeout can mean Plunk
     * took it, so a duplicate is possible and accepted. Only when Resend
     * fails too does this throw.
     *
     * @throws MailSendException
     */
    public function send(string $to, string $subject, string $body, ?string $fromName = null, ?string $idempotencyKey = null): void
    {
        // displayName() strips quotes and angle brackets, so the name cannot break either provider's from.
        $name = self::displayName($fromName) ?? $this->fromName;
        $primaryError = null;

        if ($this->primaryInUse()) {
            $primaryError = $this->attempt($this->primary, $name, $to, $subject, $body, $idempotencyKey);
            if ($primaryError === null) {
                return;
            }
            Log::warning('mail.fallback', ['provider' => $this->primary->name(), 'error' => $primaryError]);
        }

        $error = $this->attempt($this->fallback, $name, $to, $subject, $body, $idempotencyKey);
        if ($error !== null) {
            throw new MailSendException('Email send failed: '.($primaryError === null ? '' : "{$primaryError}; ").$error);
        }
    }

    /** Plunk has a key, the panel switch is on (decision 4) and no skip window is open (decision 3). */
    private function primaryInUse(): bool
    {
        return $this->primary->isConfigured()
            && PlatformSettings::current()->email_plunk_enabled
            && ! Cache::has(self::PRIMARY_SKIP_CACHE_KEY);
    }

    /** @return ?string null when the provider took the email, else what went wrong */
    private function attempt(MailProvider $provider, string $name, string $to, string $subject, string $body, ?string $idempotencyKey): ?string
    {
        $isPrimary = $provider === $this->primary;

        try {
            $response = $provider->post($this->fromEmail, $name, $to, $subject, $body, $idempotencyKey);
        } catch (ConnectionException $e) {
            if ($isPrimary) {
                $this->skipPrimary("connection failed: {$e->getMessage()}");
            }

            return "{$provider->name()}: {$e->getMessage()}";
        }

        if ($response->successful() || ($idempotencyKey !== null && $response->status() === 409)) {
            return null;
        }

        $error = "{$provider->name()}: HTTP {$response->status()} {$response->body()}";
        if ($isPrimary && ($response->serverError() || in_array($response->status(), self::PROVIDER_LEVEL_STATUSES, true))) {
            $this->skipPrimary("HTTP {$response->status()} {$response->body()}");
        }

        return $error;
    }

    /** Decision 6: one alert per skip window, not per email; `add` opens the window only once. */
    private function skipPrimary(string $reason): void
    {
        if (Cache::add(self::PRIMARY_SKIP_CACHE_KEY, true, self::PRIMARY_SKIP_SECONDS)) {
            AlertEmailFallbackJob::dispatch($this->primary->name(), $this->fallback->name(), $reason);
        }
    }

    /**
     * Send an HTML email generated from a Laravel Markdown view.
     * Uses the default mail theme without needing a full Mailable class.
     */
    public function sendView(string $to, string $subject, string $view, array $data = [], ?string $fromName = null, ?string $idempotencyKey = null): void
    {
        $body = app(Markdown::class)->render($view, $data)->toHtml();

        $this->send($to, $subject, $body, $fromName, $idempotencyKey);
    }

    /**
     * An affiliate edits its store name, so it is cleaned before it becomes
     * a sender name: no control or format characters, no quotes or angle
     * brackets, one line, at most 64 characters (ADR-116 2026-12-06 second addendum, D).
     */
    private static function displayName(?string $name): ?string
    {
        $clean = trim((string) preg_replace('/[\p{Cc}\p{Cf}"<>\s]+/u', ' ', (string) $name));

        return $clean === '' ? null : mb_substr($clean, 0, 64);
    }
}
