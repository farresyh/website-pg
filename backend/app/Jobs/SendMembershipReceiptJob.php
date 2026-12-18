<?php

namespace App\Jobs;

use App\Jobs\Concerns\RetriesCustomerEmail;
use App\Models\Membership;
use App\Services\Mail\TransactionalMailer;
use App\Services\Membership\MembershipWhatsAppReminders;
use App\Services\Payment\Charge;
use App\Support\BrandIdentity;
use App\Support\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * ADR-068 decision 9 — the membership-fee receipt, sent on every
 * genuine create/transition through `MembershipFeeService::recordFeePaid()`
 * (admin-recorded and self-serve alike). Queued, never inline on the
 * CHIP webhook thread (backend/AGENTS.md).
 *
 * The membership is already active and every caller of the seam (an
 * admin request, a webhook, the reconcile sweep) only queues this job, so
 * the mail API being down never reaches them. A failed send is retried, then
 * alerted (`RetriesCustomerEmail`, ADR-116 2026-12-06 second addendum, C); it
 * used to be logged and dropped.
 *
 * `$transition` is `subscription` | `renewal` | `reactivation` — it
 * shapes the copy (and a zero `$amountSen` renders as a complimentary
 * membership, not a broken RM0.00 receipt — S12).
 */
final class SendMembershipReceiptJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RetriesCustomerEmail, SerializesModels;

    public function __construct(
        public readonly int $membershipId,
        public readonly string $transition,
        public readonly int $amountSen,
        // ADR-154 2026-12-15 PR 5 addendum (5c): `$amountSen` is in this currency's minor units.
        public readonly string $currency = 'MYR',
    ) {}

    public function handle(TransactionalMailer $mailer): void
    {
        $membership = Membership::query()->with(['membershipPlan', 'affiliate'])->find($this->membershipId);

        if ($membership === null || $membership->membershipPlan === null) {
            Log::warning('SendMembershipReceiptJob: membership or plan gone, skipping', [
                'membership_id' => $this->membershipId,
            ]);

            return;
        }

        $tier = $membership->membershipPlan->name;
        $expires = $membership->expiresOn()->toFormattedDayDateString();

        $amountLine = $this->amountSen > 0
            ? 'Amount paid: '.Money::format(new Charge($this->currency, $this->amountSen))
            : 'Complimentary membership — no charge.';

        $opening = match ($this->transition) {
            'renewal' => "Your {$tier} membership has been renewed.",
            'reactivation' => "Welcome back — your {$tier} membership is active again.",
            default => "Your {$tier} membership is now active.",
        };

        $branding = $mailer->brandingFor($membership->affiliate);

        $mailer->sendView(
            $membership->email,
            "Your {$tier} membership — payment received",
            'emails.membership-receipt',
            [
                'tier' => $tier,
                'opening' => $opening,
                'amountLine' => $amountLine,
                'expires' => $expires,
                // The membership page of the member's own region (ADR-154 PR 7 addendum, point 10).
                'membershipUrl' => $branding['links'] ? BrandIdentity::pageUrlAt($branding['storeUrl'], $membership->regionEnum(), BrandIdentity::MEMBERSHIP) : null,
                // ADR-068 2026-11-29 addendum, decision 21: none hides the opt-in.
                ...app(MembershipWhatsAppReminders::class)->optInFor($membership, $branding['links']),
                ...$branding,
            ],
            $branding['storeName'],
        );
    }
}
