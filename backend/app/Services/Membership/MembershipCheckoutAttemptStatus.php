<?php

namespace App\Services\Membership;

/**
 * ADR-068 decision 2 — the lifecycle of one self-serve membership
 * checkout attempt.
 *
 *  - `Pending`  created; a CHIP purchase exists (or, briefly, the
 *               gateway call is still in flight).
 *  - `Paid`     the webhook (or the reconcile sweep) confirmed payment
 *               and `MembershipFeeService::recordFeePaid()` ran.
 *  - `Failed`   the gateway rejected `createPayment()` (S3), or CHIP
 *               reported the purchase as errored/cancelled.
 *  - `Expired`  never paid within the reconcile window — abandoned.
 *  - `NeedsReview` paid, but for a membership active in another region
 *               (ADR-154 2026-12-15 PR 5 addendum, point 8): nothing
 *               applied; the founder settles it.
 */
enum MembershipCheckoutAttemptStatus: string
{
    case Pending = 'pending';
    case Paid = 'paid';
    case Failed = 'failed';
    case Expired = 'expired';
    case NeedsReview = 'needs_review';
}
