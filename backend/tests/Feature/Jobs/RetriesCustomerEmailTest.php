<?php

namespace Tests\Feature\Jobs;

use App\Jobs\SendMembershipReceiptJob;
use App\Jobs\SendMembershipReminderJob;
use App\Jobs\SendNightMarketOpenEmailJob;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Services\Backup\BackupFailureAlerter;
use App\Services\Mail\MailSendException;
use App\Services\Mail\TransactionalMailer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * ADR-116 2026-12-06 addendum, decision 14, and the 2026-12-06 second addendum, C:
 * every queued customer email retries on one schedule and, when it gives
 * up, raises one throttled admin alert.
 */
class RetriesCustomerEmailTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_queued_customer_email_retries_on_the_same_schedule(): void
    {
        foreach ([new SendMembershipReceiptJob(1, 'subscription', 1990), new SendMembershipReminderJob(1), new SendNightMarketOpenEmailJob(1, '2026-12-04')] as $job) {
            $this->assertSame(4, $job->tries, $job::class);
            $this->assertSame([60, 300, 900], $job->backoff, $job::class);
        }
    }

    /** It used to log and drop a failed send; now the queue sees the failure and retries it. */
    public function test_a_failed_membership_receipt_send_is_thrown_for_the_queue_to_retry(): void
    {
        Http::fake(['*/emails' => Http::response(['error' => 'down'], 503)]);
        $plan = MembershipPlan::query()->where('name', 'Tier 1')->firstOrFail();
        $membership = Membership::query()->create([
            'affiliate_id' => $this->primaryAffiliate()->id,
            'email' => 'member@example.com',
            'membership_plan_id' => $plan->id,
            'status' => 'active',
            'cycle_started_at' => now(),
            'quota_remaining_minor' => $plan->quota_sen,
            'expires_at' => now()->addDays(30),
        ]);

        $this->expectException(MailSendException::class);

        (new SendMembershipReceiptJob($membership->id, 'subscription', 1990))->handle(app(TransactionalMailer::class));
    }

    public function test_giving_up_alerts_the_admins_once_an_hour_per_email_kind(): void
    {
        $this->mock(BackupFailureAlerter::class)
            ->shouldReceive('alert')
            ->once()
            ->withArgs(fn (string $context, string $message, string $area) => $context === 'SendMembershipReceiptJob gave up after retries'
                && str_contains($message, 'HTTP 503')
                && $area === 'Email');

        $job = new SendMembershipReceiptJob(1, 'subscription', 1990);
        $job->failed(new RuntimeException('Email send failed: HTTP 503'));
        $job->failed(new RuntimeException('Email send failed: HTTP 503'));
    }
}
