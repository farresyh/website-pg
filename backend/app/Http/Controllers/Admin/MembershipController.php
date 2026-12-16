<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Membership\RecordMembershipPaymentRequest;
use App\Models\Affiliate;
use App\Models\CustomerNotification;
use App\Models\Membership;
use App\Models\MembershipCheckoutAttempt;
use App\Models\MembershipFeeRecord;
use App\Models\MembershipReminder;
use App\Models\Order;
use App\Services\Membership\MembershipFeeService;
use App\Services\Membership\MembershipRegionMismatchException;
use App\Services\Notification\CustomerNotificationService;
use App\Services\Order\PaymentStatus;
use App\Services\Payment\Charge;
use App\Services\Region\Region;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * ADR-027 continued addendum decision 15 / Phase 6.5 (grilled
 * 2026-08-29): the admin-side member registry + fee collection, living
 * on /admin/membership alongside the tier config (MembershipPlanController).
 * `super_admin` only, same tier as the tier config.
 *
 * Q14: deliberately NOT gated on `PlatformSettings.membership_enabled` —
 * admin needs to manage members (and record real payments) regardless of
 * whether the customer-facing kill switch is on, same as the tier config
 * itself stays editable pre-launch.
 */
class MembershipController extends Controller
{
    public function __construct(private readonly MembershipFeeService $fees) {}

    /**
     * Member registry (Q9). Effective status is computed here (Q15):
     * the scheduled flip to `expired` is still inert-until-real-cron, so
     * a member past `expires_at` whose `status` hasn't been flipped yet
     * must still read as expired, not active.
     */
    public function index(Request $request): JsonResponse
    {
        $query = Membership::query()
            ->with(['membershipPlan:id,name,quota_sen', 'membershipPlan.prices', 'affiliate:id,business_name', 'whatsAppReminderSubscriptions'])
            ->withCount('orders');

        if ($affiliateId = $request->integer('affiliate_id')) {
            $query->where('affiliate_id', $affiliateId);
        }

        match ($request->query('status')) {
            'active' => $query
                ->where('status', 'active')
                ->where('expires_at', '>=', now()),
            'expired' => $query->where(function ($q) {
                $q->where('status', 'expired')->orWhere('expires_at', '<', now());
            }),
            default => null,
        };

        if ($planId = $request->integer('plan_id')) {
            $query->where('membership_plan_id', $planId);
        }

        if ($search = $request->query('search')) {
            $query->where('email', 'like', "%{$search}%");
        }

        $perPage = (int) $request->query('per_page', 25);

        return response()->json(
            $query->orderBy('created_at', 'desc')
                ->paginate($perPage)
                ->withQueryString()
                ->through(fn (Membership $membership) => $this->present($membership)),
        );
    }

    /**
     * ADR-061 decision 5: the Record Payment modal's brand picker. Only
     * internal brands with their own Membership toggle on can hold a
     * consumer membership.
     */
    public function brands(): JsonResponse
    {
        return response()->json(
            Affiliate::query()
                ->where('is_owned', true)
                ->where('membership_enabled', true)
                ->orderBy('business_name')
                ->get(['id', 'business_name'])
                ->map(fn (Affiliate $affiliate) => [
                    'id' => $affiliate->id,
                    'business_name' => $affiliate->business_name,
                ]),
        );
    }

    /**
     * ADR-068 decisions 14/15 — the per-member detail behind
     * /admin/membership/{id}. Read-only: the member's current state, its
     * fee-payment history (each linked to the ledger entry it booked),
     * its self-serve checkout attempts including the pending/failed ones
     * the flat registry can't show (the support gap this view exists
     * for), and a small member-orders summary.
     */
    public function show(Membership $membership): JsonResponse
    {
        $membership->loadMissing(['membershipPlan:id,name,quota_sen', 'membershipPlan.prices', 'affiliate:id,business_name', 'whatsAppReminderSubscriptions'])
            ->loadCount('orders');

        $feePayments = MembershipFeeRecord::query()
            ->with(['membershipPlan:id,name', 'adminUser:id,name'])
            ->where('membership_id', $membership->id)
            ->orderByDesc('id')
            ->get()
            ->map(fn (MembershipFeeRecord $record) => [
                'id' => $record->id,
                'date' => $record->created_at?->toIso8601String(),
                'plan_name' => $record->membershipPlan?->name,
                'amount_sen' => $record->amount_sen,
                'source' => $record->admin_user_id !== null
                    ? 'Admin — '.($record->adminUser?->name ?? "user #{$record->admin_user_id}")
                    : 'Self-serve',
                'reason' => $record->reason,
                'ledger_entry_id' => $record->ledger_entry_id,
            ]);

        // Attempts are keyed on (affiliate_id, email), not membership_id —
        // a row can exist before any membership does.
        $attempts = MembershipCheckoutAttempt::query()
            ->with('membershipPlan:id,name')
            ->where('affiliate_id', $membership->affiliate_id)
            ->where('email', $membership->email)
            ->orderByDesc('id')
            ->limit(25)
            ->get()
            ->map(fn (MembershipCheckoutAttempt $attempt) => [
                'id' => $attempt->id,
                'subscription_number' => $attempt->subscription_number,
                'date' => $attempt->created_at?->toIso8601String(),
                'plan_name' => $attempt->membershipPlan?->name,
                'status' => $attempt->status->value,
                'fee_sen' => $attempt->fee_sen,
                'total_charged_sen' => $attempt->total_charged_sen,
                'channel_code' => $attempt->channel_code,
            ]);

        // ADR-068 2026-10-13 addendum, decision 10, and its 2026-11-29 addendum, decision 22:
        // one history, email rows from membership_reminders and WhatsApp rows from the outbox,
        // each from its own source of truth. Three per 30-day period, so 36 is about a year.
        $emails = $membership->reminders()
            ->orderByDesc('id')
            ->limit(36)
            ->get()
            ->map(fn (MembershipReminder $reminder) => [
                'id' => "email-{$reminder->id}",
                'channel' => 'email',
                'kind' => $reminder->kind,
                'period_ends_at' => $reminder->expires_at->toIso8601String(),
                'status' => $reminder->status,
                'attempts' => $reminder->attempts,
                'error' => $reminder->error,
                'sent_at' => $reminder->sent_at?->toIso8601String(),
                'created_at' => $reminder->created_at?->toIso8601String(),
            ]);

        $whatsapp = CustomerNotification::query()
            ->where('event', CustomerNotificationService::EVENT_MEMBERSHIP_FINAL)
            ->whereIn('message_subscription_id', $membership->whatsAppReminderSubscriptions->modelKeys())
            ->orderByDesc('id')
            ->limit(12)
            ->get()
            ->map(fn (CustomerNotification $row) => [
                'id' => "whatsapp-{$row->id}",
                'channel' => 'whatsapp',
                'kind' => 'final',
                'period_ends_at' => CustomerNotificationService::membershipFinalPeriodEnd($row)?->toIso8601String(),
                'status' => $row->status,
                'attempts' => $row->attempts,
                'error' => $row->error,
                'sent_at' => $row->sent_at?->toIso8601String(),
                'created_at' => $row->created_at?->toIso8601String(),
            ]);

        $reminders = $emails->concat($whatsapp)->sortByDesc('created_at')->take(36)->values();

        $memberOrders = Order::query()
            ->where('membership_id', $membership->id)
            ->where('payment_status', PaymentStatus::Paid->value)
            ->selectRaw('COUNT(*) as count')
            ->selectRaw('COALESCE(SUM(final_amount), 0) as total_spent_sen')
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN COALESCE(normal_selling_price, selling_price) > selling_price '
                .'THEN COALESCE(normal_selling_price, selling_price) - selling_price ELSE 0 END), 0) as margin_forgone_sen'
            )
            ->first();

        return response()->json([
            'member' => $this->present($membership) + [
                'member_since' => $membership->created_at?->toIso8601String(),
            ],
            'fee_payments' => $feePayments,
            'checkout_attempts' => $attempts,
            'reminders' => $reminders,
            'orders_summary' => [
                'count' => (int) ($memberOrders->count ?? 0),
                'total_spent_sen' => (int) ($memberOrders->total_spent_sen ?? 0),
                'margin_forgone_sen' => (int) ($memberOrders->margin_forgone_sen ?? 0),
            ],
        ]);
    }

    public function recordPayment(RecordMembershipPaymentRequest $request): JsonResponse
    {
        try {
            $membership = $this->fees->recordFeePaid(
                (int) $request->validated('affiliate_id'),
                $request->validated('email'),
                (int) $request->validated('membership_plan_id'),
                (int) $request->validated('amount_sen'),
                (int) $request->user()->id,
                $request->validated('reason'),
                $request->validated('idempotency_key'),
                // Q8: an admin's manual payment is MYR.
                Region::MY,
            );
        } catch (MembershipRegionMismatchException $e) {
            // ADR-154 2026-12-15 PR 5 addendum, Q8: a manual payment is MYR, so never for a membership active abroad.
            throw ValidationException::withMessages(['email' => $e->getMessage()]);
        }

        return response()->json($this->present(
            $membership->load(['membershipPlan:id,name,quota_sen', 'membershipPlan.prices', 'affiliate:id,business_name']),
        ));
    }

    /**
     * The narrow registry shape — quota used is derived (plan quota
     * minus remaining), never a stored column, and effective status is
     * computed (see index()'s own comment). Every quota figure is in the
     * membership's own currency (ADR-154 PR 5 addendum, point 9; PR 7-prep
     * B2); a plan with no price in it has no total, so no used figure.
     *
     * @return array<string, mixed>
     */
    private function present(Membership $membership): array
    {
        $currency = $membership->regionEnum()->currency();
        $remaining = (int) $membership->quota_remaining_minor;
        $total = $membership->membershipPlan?->priceIn($currency)['quota_minor'] ?? null;

        return [
            'id' => $membership->id,
            'affiliate_id' => $membership->affiliate_id,
            'brand_name' => $membership->affiliate?->business_name,
            'email' => $membership->email,
            'plan_id' => $membership->membership_plan_id,
            'plan_name' => $membership->membershipPlan->name ?? null,
            'status' => ($membership->status->value === 'expired' || $membership->expires_at?->isPast())
                ? 'expired'
                : 'active',
            'cycle_started_at' => $membership->cycle_started_at?->toIso8601String(),
            'expires_at' => $membership->expires_at?->toIso8601String(),
            'quota_remaining' => Money::json(new Charge($currency, $remaining)),
            'quota_used' => $total === null ? null : Money::json(new Charge($currency, max(0, $total - $remaining))),
            'quota_total' => $total === null ? null : Money::json(new Charge($currency, $total)),
            'orders_count' => $membership->orders_count ?? 0,
            'whatsapp_reminder' => $membership->relationLoaded('whatsAppReminderSubscriptions') ? $membership->whatsAppReminderState() : null,
        ];
    }
}
