<?php

namespace App\Services\Mail;

/**
 * Plunk (docs.useplunk.com/api-reference/public-api/sendEmail, read
 * 2026-12-19): `POST /v1/send`, Bearer `sk_*`, `from {name, email}`,
 * `to`, `subject`, `body` (HTML). An `Idempotency-Key` runs at most once
 * in 24 hours; a reuse answers 409.
 */
final class PlunkProvider extends MailProvider
{
    public function name(): string
    {
        return 'Plunk';
    }

    protected function path(): string
    {
        return '/v1/send';
    }

    protected function payload(string $fromEmail, string $fromName, string $to, string $subject, string $html): array
    {
        return [
            'from' => ['name' => $fromName, 'email' => $fromEmail],
            'to' => $to,
            'subject' => $subject,
            'body' => $html,
        ];
    }
}
