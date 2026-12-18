<?php

namespace App\Services\Mail;

/**
 * Resend (resend.com/docs/api-reference/emails/send-email): `POST /emails`,
 * Bearer `re_*`, `from` ("Name <email>"), `to` (list), `subject`, `html`.
 * An `Idempotency-Key` replays the first answer for 24 hours; a reuse it
 * will not replay is a 409.
 */
final class ResendProvider extends MailProvider
{
    public function name(): string
    {
        return 'Resend';
    }

    protected function path(): string
    {
        return '/emails';
    }

    protected function payload(string $fromEmail, string $fromName, string $to, string $subject, string $html): array
    {
        return [
            'from' => "{$fromName} <{$fromEmail}>",
            'to' => [$to],
            'subject' => $subject,
            'html' => $html,
        ];
    }
}
