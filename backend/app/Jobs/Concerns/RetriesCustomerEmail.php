<?php

namespace App\Jobs\Concerns;

use App\Services\Backup\BackupFailureAlerter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The one reliability model for a queued customer email (ADR-116
 * 2026-12-06 addendum, decision 14; 2026-12-06 second addendum, C): the job lets a
 * failed send throw, the queue retries after 60, 300 and 900 seconds, and
 * when it gives up the job records the failure (`markEmailFailed()`) and
 * one admin alert goes out per job class per hour (area "Email").
 *
 * Known ceilings: a send the mail API took but whose response timed out is sent
 * again on retry, unless the job passes an idempotency key; and when the mail API
 * itself is down the alert (also email) fails too, leaving the log.
 * OTP is not queued and does not use this: the customer sees its error.
 */
trait RetriesCustomerEmail
{
    public int $tries = 4;

    /** @var list<int> */
    public array $backoff = [60, 300, 900];

    public function failed(?Throwable $e): void
    {
        $this->markEmailFailed($e);

        $job = class_basename(static::class);
        $error = $e?->getMessage() ?? 'Send failed';

        if (! Cache::add("customer-email-failed-alert:{$job}", true, 3600)) {
            Log::error("[Email] {$job} gave up: {$error}");

            return;
        }

        app(BackupFailureAlerter::class)->alert(
            "{$job} gave up after retries",
            "{$error} — further failures of this email in the next hour are logged, not alerted.",
            'Email',
        );
    }

    /** Records the failure where the admin panel shows it; a job with no record of its own keeps this no-op. */
    protected function markEmailFailed(?Throwable $e): void {}
}
