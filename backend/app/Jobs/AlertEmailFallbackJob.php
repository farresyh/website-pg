<?php

namespace App\Jobs;

use App\Services\Backup\BackupFailureAlerter;
use App\Services\Mail\TransactionalMailer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * ADR-027 2026-12-19 addendum, decision 6: tell every admin that Plunk
 * failed and email now goes through Resend. Queued, because the alerter
 * sends through `TransactionalMailer` itself (by then on Resend), and a
 * direct call from inside the mailer would build one from the other.
 */
class AlertEmailFallbackJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $primary,
        public readonly string $fallback,
        public readonly string $reason,
    ) {}

    public function handle(BackupFailureAlerter $alerter): void
    {
        $minutes = intdiv(TransactionalMailer::PRIMARY_SKIP_SECONDS, 60);

        $alerter->alert(
            "{$this->primary} failed, email goes through {$this->fallback}",
            "{$this->primary} answered: {$this->reason}. Every email goes through {$this->fallback} for the next {$minutes} minutes, then {$this->primary} is tried again. "
                ."While {$this->primary} is down, {$this->fallback}'s Free plan allows 100 emails a day.",
            'Email',
        );
    }
}
