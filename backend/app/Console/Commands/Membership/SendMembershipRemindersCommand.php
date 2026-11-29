<?php

namespace App\Console\Commands\Membership;

use App\Jobs\SendMembershipReminderJob;
use App\Models\MembershipReminder;
use App\Services\Membership\MembershipReminderService;
use App\Services\Notification\CustomerNotificationService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;

/**
 * ADR-068 2026-10-13 addendum: records and queues each renewal reminder
 * that is due (`MembershipReminderService` decides which). The unique
 * (membership, kind, expires_at) row is the dedupe, so a second run the
 * same day queues nothing. A row still `queued` an hour later lost its
 * job (a queue flush) and is dispatched again; the job re-checks it is
 * still due.
 */
#[Signature('app:send-membership-reminders {--dry-run : List who would be emailed; record and send nothing}')]
#[Description('Queue the membership renewal reminders due today: email at H-3 and H+1, WhatsApp at H-1 to members who opted in (Malaysia days).')]
class SendMembershipRemindersCommand extends Command
{
    public function handle(MembershipReminderService $reminders, CustomerNotificationService $notifications): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $queued = 0;

        foreach ($reminders->due() as ['membership' => $membership, 'kind' => $kind]) {
            if ($dryRun) {
                $this->line("{$kind}\t{$membership->email}\tbrand {$membership->affiliate_id}\tends {$membership->expiresOn()->toDateString()}");

                continue;
            }

            try {
                $reminder = MembershipReminder::query()->create([
                    'membership_id' => $membership->id,
                    'kind' => $kind,
                    'expires_at' => $membership->expires_at,
                    'status' => MembershipReminder::STATUS_QUEUED,
                ]);
            } catch (UniqueConstraintViolationException) {
                continue;
            }

            SendMembershipReminderJob::dispatch($reminder->id);
            $queued++;
        }

        // ADR-068 2026-11-29 addendum, decision 15: the WhatsApp reminder, to members who opted in.
        $whatsapp = 0;
        foreach ($reminders->dueOnWhatsApp() as ['subscription' => $subscription, 'membership' => $membership]) {
            if ($dryRun) {
                $this->line("whatsapp\t{$membership->email}\tbrand {$membership->affiliate_id}\tends {$membership->expiresOn()->toDateString()}");

                continue;
            }

            $notifications->membershipFinal($subscription, $membership);
            $whatsapp++;
        }

        if ($dryRun) {
            return self::SUCCESS;
        }

        $requeued = MembershipReminder::query()
            ->where('status', MembershipReminder::STATUS_QUEUED)
            ->where('updated_at', '<', now()->subHour())
            ->pluck('id')
            ->each(fn (int $id) => SendMembershipReminderJob::dispatch($id))
            ->count();

        $this->info("Queued {$queued} membership reminder email(s) and {$whatsapp} WhatsApp; re-queued {$requeued} stale email(s).");
        Log::info('Membership reminders', ['queued' => $queued, 'whatsapp' => $whatsapp, 'requeued' => $requeued]);

        return self::SUCCESS;
    }
}
