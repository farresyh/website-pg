<?php

namespace App\Services\Mail;

use App\Models\Affiliate;
use App\Support\BrandIdentity;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\Http;

/**
 * Every transactional email the platform sends goes through here: the
 * membership OTP, customer receipts, partner and admin mail (ADR-027's
 * 2026-08-29 addendum, decisions 27/29; provider moved from Plunk to
 * Resend in its 2026-12-12 addendum after Plunk disabled the project).
 * Resend's API (resend.com/docs/api-reference/emails/send-email):
 * `POST {base_url}/emails`, `Authorization: Bearer <key>`, JSON
 * `from` ("Name <email>", domain verified in Resend), `to`, `subject`,
 * `html`. Same short-timeout discipline as ChipGateway/GamevionAdapter:
 * this can be called on a customer-facing verify request, never left
 * to hang indefinitely.
 */
final class TransactionalMailer
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $apiKey,
        private readonly string $fromEmail,
        private readonly string $fromName,
        private readonly int $timeoutSeconds = 10,
        private readonly int $connectTimeoutSeconds = 5,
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
     * The transactional-send primitive — `POST {base_url}/emails` with
     * the verified sender. Every feature-specific email (membership OTP,
     * the ADR-058 affiliate set-password invite) formats its own
     * subject/body and calls this. Same short-timeout discipline as
     * ChipGateway/GamevionAdapter.
     *
     * `$fromName`: a customer email passes its brand's name (ADR-116
     * 2026-12-06 addendum, decision 7); partner and admin email leave it
     * null and go out as the configured "PekanGame".
     *
     * `$idempotencyKey`: Resend sends a request carrying a key at most once
     * per 24 hours. A retry with the same key returns the first answer; a
     * reuse it will not replay (still in flight, or a changed payload) is a
     * 409. So with a key, 409 means "already accepted" and is not a failure
     * (ADR-116 2026-12-06 second addendum, A).
     */
    public function send(string $to, string $subject, string $body, ?string $fromName = null, ?string $idempotencyKey = null): void
    {
        try {
            $response = Http::baseUrl($this->baseUrl)
                ->withToken($this->apiKey)
                ->withHeaders($idempotencyKey === null ? [] : ['Idempotency-Key' => $idempotencyKey])
                ->timeout($this->timeoutSeconds)
                ->connectTimeout($this->connectTimeoutSeconds)
                ->post('/emails', [
                    // displayName() strips quotes and angle brackets, so the name cannot break this form.
                    'from' => (self::displayName($fromName) ?? $this->fromName)." <{$this->fromEmail}>",
                    'to' => [$to],
                    'subject' => $subject,
                    'html' => $body,
                ]);
        } catch (ConnectionException $e) {
            throw new MailSendException("Email send failed: {$e->getMessage()}", previous: $e);
        }

        if ($idempotencyKey !== null && $response->status() === 409) {
            return;
        }

        if (! $response->successful()) {
            throw new MailSendException("Email send failed: HTTP {$response->status()} {$response->body()}");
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
