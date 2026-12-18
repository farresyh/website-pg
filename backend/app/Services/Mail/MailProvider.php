<?php

namespace App\Services\Mail;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * One email API behind `TransactionalMailer` (ADR-027 2026-12-19 addendum):
 * Plunk first, Resend as the fallback. A provider only posts one email and
 * hands back the answer; what a failure means (fall back, skip Plunk) is
 * decided once, in `TransactionalMailer::send()`.
 */
abstract class MailProvider
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $apiKey,
        private readonly int $timeoutSeconds = 10,
        private readonly int $connectTimeoutSeconds = 5,
    ) {}

    abstract public function name(): string;

    abstract protected function path(): string;

    /** @return array<string, mixed> */
    abstract protected function payload(string $fromEmail, string $fromName, string $to, string $subject, string $html): array;

    public function isConfigured(): bool
    {
        return $this->apiKey !== '';
    }

    /**
     * Short timeouts, as ChipGateway/GamevionAdapter: the OTP is sent on a
     * customer-facing request and must never hang.
     *
     * @throws ConnectionException
     */
    public function post(string $fromEmail, string $fromName, string $to, string $subject, string $html, ?string $idempotencyKey): Response
    {
        return Http::baseUrl($this->baseUrl)
            ->withToken($this->apiKey)
            ->withHeaders($idempotencyKey === null ? [] : ['Idempotency-Key' => $idempotencyKey])
            ->timeout($this->timeoutSeconds)
            ->connectTimeout($this->connectTimeoutSeconds)
            ->post($this->path(), $this->payload($fromEmail, $fromName, $to, $subject, $html));
    }
}
