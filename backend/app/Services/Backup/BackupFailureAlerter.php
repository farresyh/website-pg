<?php

namespace App\Services\Backup;

use App\Models\AdminUser;
use App\Services\Mail\MailSendException;
use App\Services\Mail\TransactionalMailer;
use Illuminate\Support\Facades\Log;

/**
 * ADR-039 decision 7: `Log::critical()` plus an email to every admin
 * user on any failed backup run. (There is no Telegram sender; the
 * SET-9 fields were removed 2026-10-10.) Shared by the raw
 * BackupHasFailed/CleanupHasFailed spatie events
 * (App\Listeners\Backup\LogAndAlertBackupFailure) and by
 * `App\Console\Commands\Backup\RunBackupCommand` for the restore-test-
 * failed case, which isn't a spatie event at all.
 *
 * Routed through `TransactionalMailer` (ADR-027's transactional-email seam,
 * already proven live for membership OTP), not Laravel's native
 * `Mail::` facade — found 2026-09-14 that `MAIL_MAILER` is `log` in
 * production (never provisioned), so every prior `BackupFailedMail`
 * send since go-live (2026-09-02) silently wrote to the log instead of
 * reaching an inbox. The old `App\Mail\BackupFailedMail` Mailable +
 * its blade view were deleted with this change — this was their only
 * caller, confirmed via a repo-wide grep before removing them.
 */
class BackupFailureAlerter
{
    public function __construct(private readonly TransactionalMailer $mailer) {}

    /**
     * `$area` (ADR-048 addendum, 2026-09-29): the same email-to-every-admin
     * path also carries Horizon long-wait alerts — see AlertOnLongQueueWait.
     */
    public function alert(string $context, string $message, string $area = 'Backup'): void
    {
        Log::critical("[{$area}] {$context}: {$message}");

        $recipients = AdminUser::query()->where('is_active', true)->pluck('email');

        foreach ($recipients as $email) {
            try {
                $this->mailer->sendView(
                    $email,
                    "[PekanGame {$area}] {$context}",
                    'emails.backup-failure',
                    [
                        'heading' => $area === 'Backup' ? 'Backup Failure' : $area,
                        'context' => $context,
                        'messageText' => $message,
                    ]
                );
            } catch (MailSendException $e) {
                // One admin's bad/bouncing address shouldn't swallow the
                // alert for everyone else — log and keep going. This is
                // itself already inside the "something is wrong" path,
                // so there's no further alert to send about an alert
                // failing.
                Log::critical("[{$area}] failed to send failure alert to {$email}: {$e->getMessage()}");
            }
        }
    }
}
