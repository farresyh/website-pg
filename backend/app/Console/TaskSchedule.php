<?php

namespace App\Console;

use App\Jobs\SyncSupplierPricesJob;
use App\Models\PriceSyncRun;
use App\Models\Supplier;
use App\Models\SupplierBalanceReading;
use App\Models\SupplierLoginLink;
use App\Support\MalaysiaTime;
use Illuminate\Console\Scheduling\Schedule;

/**
 * ADR-122: the one definition of every scheduled task. `routes/console.php`
 * registers it on the real scheduler; `SchedulerLiveness` builds a
 * throwaway `Schedule` from it to judge each task's heartbeat, because an
 * HTTP request never loads `routes/console.php`.
 *
 * Every task needs a unique `name()`, a tier below, and
 * `withoutOverlapping(self::OVERLAP_EXPIRY_MINUTES)` — TaskScheduleTest
 * enforces all three.
 */
class TaskSchedule
{
    /**
     * Laravel's default lock expiry is 1440 minutes: a process killed
     * mid-task (reboot, OOM) would skip that task for a day. 30 can't cause
     * overlap for an hourly or daily task; the 15-minute reconciliations
     * are overlap-safe (each outcome is applied under lockForUpdate).
     */
    public const OVERLAP_EXPIRY_MINUTES = 30;

    /** Stale → /api/health 503 → UptimeRobot alert. */
    public const CRITICAL = [
        'price-sync',
        'payment-reconciliation',
        'delivery-reconciliation',
        'wallet-topup-reconciliation',
        'wallet-order-auto-refund',
        'reseller-tier-change-apply',
        'rebate-month-finalize',
        'rebate-reward-expiry',
        'database-backup',
        'database-backup-cleanup',
        'openwa-backup',
        'membership-cycle-reset',
        'membership-payment-reconciliation',
        'membership-renewal-reminders',
        'affiliate-tier-fee-charge',
        'affiliate-payout-open',
        'supplier-balance-refresh',
        'supplier-balance-month-end-snapshot',
        'order-credential-wipe',
        'whatsapp-outbox-alert',
        'clip-tracking',
        'clip-payout-open',
        'fx-quote-publish',
        'payment-method-health',
    ];

    /** Stale → admin Dashboard only. */
    public const ROUTINE = [
        'voucher-expiry',
        'closed-month-check',
        'accounting-task-pruning',
        'late-settlement-check',
        'gateway-payout-sync',
        'player-validation-pruning',
        'tracking-context-pruning',
        'tracking-failure-alert',
        'supplier-request-log-pruning',
        'job-batch-pruning',
        'report-assistant-audit-log-pruning',
        'sync-log-pruning',
        'credential-reveal-pruning',
        'supplier-login-link-pruning',
        'supplier-balance-reading-pruning',
        'reseller-whatsapp-pending-link-pruning',
        'reseller-bot-command-log-pruning',
        'partner-application-pruning',
        'cs-knowledge-suggestions',
        'cs-message-pruning',
        'cs-handover-follow-up',
        'stale-cache-pruning',
        'affiliate-domain-status-sync',
        'horizon-snapshot',
        'rebate-progress-notify',
        'price-sync-staleness-check',
        'order-loss-digest',
        'night-market-weekly-alert',
        'night-market-open-notify',
        'reseller-dormancy',
        'unpaid-self-serve-close',
        'server-patch-check',
        'digiflazz-seller-optimizer',
        'digiflazz-seller-optimizer-requested',
        'clip-snapshot-pruning',
        'clipper-unverified-discard',
        'clip-platform-access-check',
        'order-payment-receipt-sweep',
        'mcp-oauth-pruning',
        'sandbox-order-advance',
        'sandbox-order-pruning',
    ];

    public static function isCritical(string $name): bool
    {
        return in_array($name, self::CRITICAL, true);
    }

    public static function define(Schedule $schedule): void
    {
        $overlap = self::OVERLAP_EXPIRY_MINUTES;

        // ADR-015 decision #6: writes its own PriceSyncRun row
        // (triggered_by='system') the same way the manual "Sync All Prices Now"
        // trigger does, so Sync History (ADR-016) shows both uniformly. Active
        // in production since the Forge cutover (2026-09-02).
        //
        // Skips creating a run entirely when there is no syncable supplier — an
        // active Supplier row with a non-empty api_config. Pre-launch (and any
        // time every supplier is paused/unconfigured) there is nothing to sync,
        // and a run per tick would just be Sync-History noise. The manual
        // trigger (PriceSyncController::store) is deliberately not gated this
        // way — the founder can still fire one to prove the pipeline.
        $priceSyncIntervalMinutes = config('packages.price_sync_interval_minutes');

        $schedule->call(function () {
            $hasSyncableSupplier = Supplier::query()
                ->where('is_active', true)
                ->get()
                ->contains(fn (Supplier $supplier) => $supplier->isSyncable());

            if (! $hasSyncableSupplier) {
                return;
            }

            $run = PriceSyncRun::query()->create(['status' => 'queued', 'triggered_by' => 'system']);
            SyncSupplierPricesJob::dispatch($run);
        })->cron("*/{$priceSyncIntervalMinutes} * * * *")
            ->name('price-sync')
            ->withoutOverlapping($overlap);

        // ADR-015 2026-10-17 addendum (PRD §16 item 106) — emails admins when a
        // supplier's prices stop syncing. Inline in the scheduler, so it still
        // fires when the queue that runs price-sync is down.
        $schedule->command('app:check-price-sync-staleness')
            ->cron('*/15 * * * *')
            ->name('price-sync-staleness-check')
            ->withoutOverlapping($overlap);

        // ADR-021 (PAY-3) — catches orders whose payment webhook never
        // arrived — see ReconcilePendingPaymentsCommand's own docblock.
        $schedule->command('app:reconcile-pending-payments')
            ->cron('*/15 * * * *')
            ->name('payment-reconciliation')
            ->withoutOverlapping($overlap);

        // ADR-026 (ORD-10) — delivery-side counterpart to the payment
        // reconciliation above. Catches orders whose supplier order-creation
        // outcome is ambiguous — see ReconcilePendingDeliveriesCommand.
        $schedule->command('app:reconcile-pending-deliveries')
            ->cron('*/15 * * * *')
            ->name('delivery-reconciliation')
            ->withoutOverlapping($overlap);

        // ADR-073 decision 3(a) / PR-G planning addendum decision 9 — same
        // 15-min cadence as payment-reconciliation above (not membership's own
        // daily one): a WalletTopupAttempt's whole window is only 30 minutes
        // (decision 8), so a coarser cadence would risk recovering a genuinely
        // paid top-up hours late. See ReconcilePendingWalletTopupsCommand's own
        // docblock.
        $schedule->command('app:reconcile-pending-wallet-topups')
            ->cron('*/15 * * * *')
            ->name('wallet-topup-reconciliation')
            ->withoutOverlapping($overlap);

        // ADR-139 decisions 26–29: a Failed wallet order goes back to the
        // reseller's Purchase Balance within a minute, with no admin click.
        $schedule->command('app:refund-failed-wallet-orders')
            ->everyMinute()
            ->name('wallet-order-auto-refund')
            ->withoutOverlapping($overlap);

        // ADR-116 2026-11-14 addendum, decision 10: a WhatsApp message stuck,
        // failed or of unknown outcome reaches an admin's inbox.
        $schedule->command('app:alert-whatsapp-outbox')
            ->everyMinute()
            ->name('whatsapp-outbox-alert')
            ->withoutOverlapping($overlap);

        // ADR-116 2026-12-06 second addendum, B: an order payment receipt
        // whose dispatch was lost is queued again.
        $schedule->command('app:redispatch-order-payment-receipts')
            ->everyTenMinutes()
            ->name('order-payment-receipt-sweep')
            ->withoutOverlapping($overlap);

        // ADR-111 2026-11-15 addendum: yesterday's (Malaysia) loss-making
        // deliveries, emailed at 08:00 KL (00:00 UTC).
        $schedule->command('app:alert-order-losses')
            ->daily()
            ->name('order-loss-digest')
            ->withoutOverlapping($overlap);

        // ADR-141 decision 26: Friday 20:00 KL (12:00 UTC), the moment Night Market opens.
        $schedule->command('app:night-market-open-notify')
            ->weeklyOn(5, '12:00')
            ->name('night-market-open-notify')
            ->withoutOverlapping($overlap);

        // ADR-141 decision 18: Monday 08:00 KL (00:00 UTC), after the weekend window closes.
        $schedule->command('app:night-market-weekly-alert')
            ->weeklyOn(1, '00:00')
            ->name('night-market-weekly-alert')
            ->withoutOverlapping($overlap);

        // ADR-145 decision 3: 09:00 MYT, a working-hours email.
        $schedule->command('app:check-server-patches')
            ->dailyAt('01:00')
            ->name('server-patch-check')
            ->withoutOverlapping($overlap);

        // ADR-146 decision 5: 06:00, 19:00 and 23:00 MYT. Since the Chrome
        // relay (2026-12-10 addendum) this only queues a run; the task below
        // starts it once a Chrome is online.
        $schedule->command('app:optimize-digiflazz-sellers')
            ->cron('0 11,15,22 * * *')
            ->name('digiflazz-seller-optimizer')
            ->withoutOverlapping($overlap);

        // Starts a queued run (scheduled or Run now) once a Chrome is ready,
        // within a minute. A run reads about 1,200 seller lists at a paced
        // rate (20-40 minutes), so it runs in the background, off every
        // queue lane (2026-11-23 addendum); a lock keeps runs from overlapping.
        $schedule->command('app:optimize-digiflazz-sellers --requested')
            ->everyMinute()
            ->name('digiflazz-seller-optimizer-requested')
            ->withoutOverlapping($overlap)
            ->runInBackground();

        // ADR-142 decision 23: 10:00 MYT, so the warning and notice arrive in the day.
        $schedule->command('app:deactivate-dormant-resellers')
            ->dailyAt('02:00')
            ->name('reseller-dormancy')
            ->withoutOverlapping($overlap);

        // ADR-133 2026-12-23 addendum, decision 10: after the dormancy run, close self-serve
        // accounts that never paid and have been off for 30 days.
        $schedule->command('app:close-unpaid-self-serve-resellers')
            ->dailyAt('02:30')
            ->name('unpaid-self-serve-close')
            ->withoutOverlapping($overlap);

        // ADR-139 decision 7: a tier change takes effect at 00:00 KL on the
        // 1st (16:00 UTC); hourly so a missed run catches up.
        $schedule->command('app:apply-reseller-tier-changes')
            ->hourly()
            ->name('reseller-tier-change-apply')
            ->withoutOverlapping($overlap);

        // ADR-139 decisions 9-12: just after 00:00 KL (16:00 UTC), expire
        // rewards whose window closed, then finalise the month that ended.
        // Daily, so a missed run catches up the next day.
        $schedule->command('app:expire-rebate-rewards')
            ->dailyAt('16:05')
            ->name('rebate-reward-expiry')
            ->withoutOverlapping($overlap);

        // ADR-153 decision 6: just after a Malaysia day ends (vouchers expire at its last second),
        // return expired vouchers' unspent part to whoever paid (ADR-158). ROUTINE: the month close runs it too.
        $schedule->command('app:return-expired-vouchers')
            ->dailyAt('16:15')
            ->name('voucher-expiry')
            ->withoutOverlapping($overlap);

        $schedule->command('app:finalize-rebate-months')
            ->dailyAt('16:10')
            ->name('rebate-month-finalize')
            ->withoutOverlapping($overlap);

        // ADR-139 decision 47: step and reminder messages, off the money path.
        $schedule->command('app:notify-rebate-progress')
            ->everyTenMinutes()
            ->name('rebate-progress-notify')
            ->withoutOverlapping($overlap);

        // ADR-148 decision 32: each PekanClip clip is checked once its last check is 12 hours old.
        $schedule->command('clip:track')
            ->hourly()
            ->name('clip-tracking')
            ->withoutOverlapping($overlap);

        // ADR-148 2026-12-06 addendum: a sign-up nobody verified in 24 hours frees its email and phone.
        $schedule->command('clipper:discard-unverified')
            ->hourly()
            ->name('clipper-unverified-discard')
            ->withoutOverlapping($overlap);

        // ADR-148 Y4: each connected account's access is proven at least every 24 hours; a revoked
        // grant is disconnected (data deleted). Hourly so a missed run costs an hour, not a day.
        $schedule->command('clip:check-platform-access')
            ->hourly()
            ->name('clip-platform-access-check')
            ->withoutOverlapping($overlap);

        // ADR-148 decision 43 and TikTok's 2026-12-06 grant: raw clip checks are kept no more
        // than 30 days, so the pruner runs hourly (daily let a row live up to 31 days).
        $schedule->command('clip:prune-snapshots')
            ->hourly()
            ->name('clip-snapshot-pruning')
            ->withoutOverlapping($overlap);

        // ADR-021 — prunes player_validations PII past its retention window —
        // see PrunePlayerValidationsCommand's own docblock.
        // ADR-151 decision 12: attribution context lives 30 days.
        $schedule->command('app:prune-tracking-contexts')
            ->daily()
            ->name('tracking-context-pruning')
            ->withoutOverlapping($overlap);

        // ADR-151 decision 13: one email when a server-side tracking delivery failed.
        $schedule->command('app:alert-tracking-failures')
            ->daily()
            ->name('tracking-failure-alert')
            ->withoutOverlapping($overlap);

        $schedule->command('app:prune-player-validations')
            ->daily()
            ->name('player-validation-pruning')
            ->withoutOverlapping($overlap);

        // ADR-051 — prunes supplier_request_logs past its (split) retention
        // window — see PruneSupplierRequestLogsCommand's own docblock.
        $schedule->command('app:prune-supplier-request-logs')
            ->daily()
            ->name('supplier-request-log-pruning')
            ->withoutOverlapping($overlap);

        // ADR-137 2026-11-05 decision 3: each price-sync run is a Bus::batch,
        // one `job_batches` row; a finished batch is kept a week.
        $schedule->command('queue:prune-batches', ['--hours' => 168])
            ->daily()
            ->name('job-batch-pruning')
            ->withoutOverlapping($overlap);

        // ADR-087 decision 8 — prunes report_assistant_audit_logs past its
        // 90-day retention window — see PruneReportAssistantAuditLogsCommand.
        $schedule->command('app:prune-report-assistant-audit-logs')
            ->daily()
            ->name('report-assistant-audit-log-pruning')
            ->withoutOverlapping($overlap);

        // ADR-147 decision 19 — package on/off history kept 180 days.
        $schedule->command('app:prune-sync-logs')
            ->daily()
            ->name('sync-log-pruning')
            ->withoutOverlapping($overlap);

        // ADR-124 decision 7 (2026-10-18 addendum) — the one place a
        // customer's game login is wiped; critical, because a stale sweep
        // keeps passwords past the promise made at checkout.
        $schedule->command('app:wipe-order-credentials')
            ->cron('*/15 * * * *')
            ->name('order-credential-wipe')
            ->withoutOverlapping($overlap);

        // ADR-160 decision 4: test orders waiting on their next step. Not
        // CRITICAL: a stopped sandbox is no customer's problem.
        $schedule->command('app:advance-sandbox-orders')
            ->everyMinute()
            ->name('sandbox-order-advance')
            ->withoutOverlapping($overlap);

        $schedule->command('app:prune-sandbox-orders')
            ->daily()
            ->name('sandbox-order-pruning')
            ->withoutOverlapping($overlap);

        // ADR-124 decision 11 — credential_reveals kept one year.
        $schedule->command('app:prune-credential-reveals')
            ->daily()
            ->name('credential-reveal-pruning')
            ->withoutOverlapping($overlap);

        // ADR-083 2026-12-04 addendum, decision 7 — balance readings past 13 months.
        $schedule->command('model:prune', ['--model' => [SupplierBalanceReading::class]])
            ->daily()
            ->name('supplier-balance-reading-pruning')
            ->withoutOverlapping($overlap);

        // ADR-155 decision 17 — never-allowed MCP clients, dead tokens, calls past 90 days.
        $schedule->command('app:prune-mcp-oauth')
            ->daily()
            ->name('mcp-oauth-pruning')
            ->withoutOverlapping($overlap);

        // ADR-125 decision 50 — a supplier login link past its expiry.
        $schedule->command('model:prune', ['--model' => [SupplierLoginLink::class]])
            ->daily()
            ->name('supplier-login-link-pruning')
            ->withoutOverlapping($overlap);

        // PR-F build addendum (ADR-075) — prunes whatsapp_pending_links
        // past its 24h TTL and reseller_bot_command_logs past its 7-day
        // retention — see each command's own docblock.
        $schedule->command('app:prune-reseller-whatsapp-pending-links')
            ->hourly()
            ->name('reseller-whatsapp-pending-link-pruning')
            ->withoutOverlapping($overlap);

        $schedule->command('app:prune-reseller-bot-command-logs')
            ->daily()
            ->name('reseller-bot-command-log-pruning')
            ->withoutOverlapping($overlap);

        // ADR-133 decision 9 — reseller applications and KYC files past the
        // retention the PDPA notices promise. See PrunePartnerApplicationsCommand.
        $schedule->command('app:prune-partner-applications')
            ->daily()
            ->name('partner-application-pruning')
            ->withoutOverlapping($overlap);

        // ADR-136 decision 10 (PR 2): finished CS chats become knowledge
        // suggestions; 19:00 UTC = 03:00 MYT, after staff hours end.
        $schedule->command('cs:suggest-knowledge')
            ->dailyAt('19:00')
            ->name('cs-knowledge-suggestions')
            ->withoutOverlapping($overlap);

        // ADR-136 2026-12-26 addendum, decision 8: remind staff, or give the chat back.
        $schedule->command('cs:follow-up-handovers')
            ->everyFiveMinutes()
            ->name('cs-handover-follow-up')
            ->withoutOverlapping($overlap);

        // ADR-136 decision 30: masked CS messages and suggestions kept 2 years.
        $schedule->command('cs:prune-messages')
            ->daily()
            ->name('cs-message-pruning')
            ->withoutOverlapping($overlap);

        // ADR-077 decision 3 — the `database` cache store has no lazy-sweep for
        // keys that expire without being read again. No-op on the redis-primary
        // production path (ADR-077 decision 1); keeps the `cache` table from
        // bloating in any environment left on CACHE_STORE=database.
        $schedule->command('app:prune-stale-cache')
            ->daily()
            ->name('stale-cache-pruning')
            ->withoutOverlapping($overlap);

        // ADR-039 decision 2 — `--triggered-by=system` distinguishes this from
        // the manual "Backup Now" admin action, both of which go through the
        // same RunBackupCommand (dump -> locate archive -> decision 8's restore
        // test -> one BackupRun row). 02:07, not 02:00 (item 97): off the minute
        // price sync and the */15 jobs start on, since the restore test also
        // writes to the same database server.
        $schedule->command('app:run-backup', ['--source' => 'database', '--triggered-by' => 'system'])
            ->dailyAt('02:07')
            ->name('database-backup')
            ->withoutOverlapping($overlap);

        // ADR-039 decision 6 — retention/auto-thinning (7 daily + 4 weekly + 6
        // monthly, config/backup.php's `cleanup.default_strategy`). Scheduled
        // an hour after the backup above (not chained — Laravel's scheduler has
        // no native "run after this other named task" dependency) so a fresh
        // run always exists on disk before old ones are thinned.
        $schedule->command('backup:clean')
            ->dailyAt('03:00')
            ->name('database-backup-cleanup')
            ->withoutOverlapping($overlap);

        // ADR-039 2026-10-22 addendum — the OpenWA gateway's data (SQLite +
        // WhatsApp session keys), off the box to R2. 19:37 UTC = 03:37 MYT,
        // the quietest hour: OpenWA's snapshot holds its writes for under a
        // second. Its 14-day pruning runs inside the job, after a passing
        // restore test. Critical: losing it means re-pairing both numbers.
        $schedule->command('app:run-backup', ['--source' => 'openwa', '--triggered-by' => 'system'])
            ->dailyAt('19:37')
            ->name('openwa-backup')
            ->withoutOverlapping($overlap);

        // ADR-027 Phase 6 — refills quota_remaining_minor for any membership whose
        // rolling 30-day cycle has elapsed — see ResetMembershipCyclesCommand.
        $schedule->command('app:reset-membership-cycles')
            ->daily()
            ->name('membership-cycle-reset')
            ->withoutOverlapping($overlap);

        // ADR-068 decision 10 — catches a self-serve membership subscription
        // whose CHIP webhook was never delivered; completes it from the
        // gateway's own status, or expires a genuinely abandoned attempt. See
        // ReconcilePendingMembershipPaymentsCommand's own docblock.
        $schedule->command('app:reconcile-pending-membership-payments')
            ->daily()
            ->name('membership-payment-reconciliation')
            ->withoutOverlapping($overlap);

        // ADR-068 2026-10-13 addendum — renewal-reminder emails (H-3 and H+1).
        // 10:00 Malaysia time, after the 08:00 MYT cycle reset; the selection
        // reads expires_at, not status, so the order between them doesn't matter.
        $schedule->command('app:send-membership-reminders')
            ->dailyAt('10:00')
            ->timezone(MalaysiaTime::TIMEZONE)
            ->name('membership-renewal-reminders')
            ->withoutOverlapping($overlap);

        // ADR-056 — collects the monthly affiliate wholesale-tier subscription
        // fee from each affiliate's earnings balance and drives active -> grace
        // (3 days) -> lapsed on an unpaid cycle — see
        // ChargeAffiliateTierFeesCommand's own docblock.
        $schedule->command('app:charge-affiliate-tier-fees')
            ->daily()
            ->name('affiliate-tier-fee-charge')
            ->withoutOverlapping($overlap);

        // ADR-132 — opens the monthly payout ticket per affiliate. Daily, not
        // monthly: the payout_period unique index makes a repeat a no-op, so a
        // missed 1st self-heals. 00:10 Malaysia time, just after the 1st's
        // cut-off; the fee command above runs at 08:00 MYT and the payout's
        // fee reserve already covers it.
        $schedule->command('app:open-affiliate-payouts')
            ->dailyAt('00:10')
            ->timezone(MalaysiaTime::TIMEZONE)
            ->name('affiliate-payout-open')
            ->withoutOverlapping($overlap);

        // ADR-148 decision 38: the clipper payout tickets, the same shape and time as the
        // affiliate opener above.
        $schedule->command('clip:open-payouts')
            ->dailyAt('00:10')
            ->timezone(MalaysiaTime::TIMEZONE)
            ->name('clip-payout-open')
            ->withoutOverlapping($overlap);

        // ADR-154 2026-12-13 quote addendum, decision 5: the SGD/PHP selling quote.
        // Every 15 minutes from :05 (the minute marks are the same in MYT), so the
        // morning probe lands at 06:05, after HitPay's 06:00 refresh (2026-12-17
        // pre-launch addendum, point 3); each run decides whether to probe.
        $schedule->command('app:publish-fx-quotes')
            ->cron('5-59/15 * * * *')
            ->name('fx-quote-publish')
            ->withoutOverlapping($overlap);

        // ADR-154 2026-12-27 addendum: hides a foreign method that can't start
        // a payment and shows it again; each run decides which methods to check.
        $schedule->command('app:check-payment-methods')
            ->cron('5-59/15 * * * *')
            ->name('payment-method-health')
            ->withoutOverlapping($overlap);

        // ADR-083 2026-12-04 addendum, decision 3 (was daily, ADR-069 decision
        // 12): every five minutes, reads each supplier whose own reading
        // interval (default 60 minutes) has passed. See RefreshSupplierBalancesCommand.
        $schedule->command('app:refresh-supplier-balances')
            ->everyFiveMinutes()
            ->name('supplier-balance-refresh')
            ->withoutOverlapping($overlap);

        // ADR-083 2026-11-25 addendum, decision 9 — each API supplier's own
        // balance at the instant the month ends, for the month-end pack. Monthly
        // and exactly at 00:00 KL, not daily: a later run would be a different
        // instant, and a missed one can't be retaken (CRITICAL).
        // ADR-083 2026-11-25 (Monthly Summary speed) addendum, decision 3 —
        // ADR-127 decision 3's alert: a closed month must not move. Stores
        // each close's live figure for the Monthly Summary preview.
        $schedule->command('app:check-closed-months')
            ->dailyAt('03:30')
            ->timezone(MalaysiaTime::TIMEZONE)
            ->name('closed-month-check')
            ->withoutOverlapping($overlap);

        // ADR-083 2026-12-29 addendum, decision 15: exports hold customers' order numbers, so their files go after a day.
        $schedule->command('app:prune-accounting-tasks')
            ->hourly()
            ->name('accounting-task-pruning')
            ->withoutOverlapping($overlap);

        // ADR-022 2026-12-10 addendum, decision 5: payouts turn paid in the early afternoon, the day after they reach the bank.
        $schedule->command('app:sync-gateway-payouts')
            ->dailyAt('18:00')
            ->timezone(MalaysiaTime::TIMEZONE)
            ->name('gateway-payout-sync')
            ->withoutOverlapping($overlap);

        // ADR-022 2026-12-04 addendum, decision 25: a payment past its gateway's settlement days.
        $schedule->command('app:check-late-settlements')
            ->dailyAt('09:00')
            ->timezone(MalaysiaTime::TIMEZONE)
            ->name('late-settlement-check')
            ->withoutOverlapping($overlap);

        $schedule->command('app:snapshot-supplier-balances')
            ->monthlyOn(1, '00:00')
            ->timezone(MalaysiaTime::TIMEZONE)
            ->name('supplier-balance-month-end-snapshot')
            ->withoutOverlapping($overlap);

        // ADR-060 (2026-09-06 "domain lifecycle" addendum, section H) — polls
        // the hosting provider for every pending/failed affiliate custom domain,
        // tears down domains stuck pending past the 14-day TTL, and sends day-3 /
        // day-7 DNS reminders. The portal "Check now" button is the on-demand
        // path; this is the backstop. See SyncAffiliateDomainStatusCommand.
        $schedule->command('app:sync-affiliate-domain-status')
            ->daily()
            ->name('affiliate-domain-status-sync')
            ->withoutOverlapping($overlap);

        // ADR-048 addendum (2026-09-29, audit Wave 4 Low): Horizon's metrics/graphs
        // stay empty without this — snapshots are never taken on their own.
        $schedule->command('horizon:snapshot')
            ->everyFiveMinutes()
            ->name('horizon-snapshot')
            ->withoutOverlapping($overlap);
    }
}
