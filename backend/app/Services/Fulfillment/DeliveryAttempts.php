<?php

namespace App\Services\Fulfillment;

use App\Models\Order;
use App\Models\OrderDeliveryLeg;
use App\Models\OrderResendAttempt;
use App\Services\Order\DeliveryStatus;

/**
 * The delivery history of an order and its combo legs (ADR-106): one
 * `order_resend_attempts` row for each attempt, written and closed under the
 * caller's lock and in its transaction, so a row never outlives an outcome
 * that was rolled back. OrderResendService and OrderFailoverService write the
 * rows of a resend, a failover and a hold themselves; they are closed here.
 */
final class DeliveryAttempts
{
    /**
     * ADR-106 decision 3, widened by its 2026-09-21 addendum: the
     * durable counterpart to the admin's synthesized "Initial Delivery"
     * row — writes an `order_resend_attempts` row for EVERY fulfillment
     * attempt now, not just the first (`attempt_type` discriminates
     * `initial` vs `retry`), called from inside fulfill()'s own
     * transaction (all three outcome branches) right after $locked's
     * delivery_status/supplier_response have been updated for this
     * call's real outcome, so it only ever commits alongside that
     * outcome — never orphaned by a mid-flight exception.
     *
     * `triggered_by`/`note` come from wherever this call originated —
     * an admin's `retryDelivery()` click, or null for every
     * system-triggered dispatch (CHIP webhook, checkout, reseller
     * placement, both reconciliation paths). `package_id`/
     * `cost_price_sen`/`standard_selling_price_sen` are the order's own
     * checkout-frozen values — a plain retry never swaps package (only
     * `OrderResendService::resend()` can, ADR-017). `price_diff_sen` is
     * always null here (decision 4) — no live-cost comparison is ever
     * made on this path, unlike a resend's real diff.
     */
    public function recordOrder(Order $locked, bool $wasNotStarted, ?string $triggeredBy, ?string $note): void
    {
        $outcome = match ($locked->delivery_status) {
            DeliveryStatus::Delivered => 'success',
            DeliveryStatus::Pending => 'pending',
            // NeedsReview collapses into 'failed', as in OrderResendService::resend().
            default => 'failed',
        };

        // ADR-147 decisions 11 and 14: the attempt after a failover or a
        // hold closes that row (written pending with the package it sends)
        // instead of adding an `initial` one, so the order's history reads
        // refused, failover, outcome.
        $requeued = $this->pendingFollowUp($locked);

        if ($requeued !== null) {
            $requeued->update(['outcome' => $outcome, 'supplier_response' => $locked->supplier_response]);

            return;
        }

        OrderResendAttempt::query()->create([
            'order_id' => $locked->id,
            'attempt_type' => $wasNotStarted ? 'initial' : 'retry',
            'package_id' => $locked->package_id,
            'cost_price_sen' => $locked->cost_price,
            'standard_selling_price_sen' => $locked->standard_selling_price,
            'price_diff_sen' => null,
            'outcome' => $outcome,
            'supplier_response' => $locked->supplier_response,
            'note' => $note,
            'triggered_by' => $triggeredBy,
        ]);
    }

    /**
     * ADR-106 addendum (2026-09-21) — the leg-scoped twin of
     * recordOrder() above, closing decision 1's own
     * "non-combo only for now" deferral: a combo leg's own mutable
     * columns (`status`/`failure_reason`/`supplier_reference`) get
     * overwritten on every attempt exactly like a plain order's used to
     * before ADR-106 — this writes the leg's own durable per-attempt
     * row instead. ADR-103 decision 10: written `pending` with the claim,
     * so a killed worker still leaves it with the right `attempt_type`;
     * closeLeg() closes it with the real outcome.
     *
     * `package_id` here is the LEG's own component package, not the
     * order's (a combo order's own `package_id` is the combo SKU
     * itself, meaningless per-leg). `standard_selling_price_sen` reads
     * the leg's own frozen `selling_price_sen` (ADR-107 decision 1).
     * `cost_price_sen` reads the component's LIVE cost — no frozen
     * snapshot exists for it (same reason `ComboFulfillment::resolveOutcome()`'s own
     * profit reconciliation reads it live, see that method's doc
     * comment) — and `price_diff_sen` stays null (grill Q3, deferred):
     * this addendum closes the missing-audit-trail gap, not a
     * leg-level cost-drift reconciliation, which is ADR-107's own
     * domain.
     */
    public function openLeg(OrderDeliveryLeg $lockedLeg, bool $wasLegNotStarted, ?string $triggeredBy, ?string $note): void
    {
        OrderResendAttempt::query()->create([
            'order_id' => $lockedLeg->order_id,
            'order_delivery_leg_id' => $lockedLeg->id,
            'attempt_type' => $wasLegNotStarted ? 'initial' : 'retry',
            'package_id' => $lockedLeg->component_package_id,
            'cost_price_sen' => $lockedLeg->componentPackage->cost_price,
            'standard_selling_price_sen' => $lockedLeg->selling_price_sen,
            'price_diff_sen' => null,
            // ADR-103 decision 10: written with the claim, so a killed worker
            // still leaves it. closeLeg() closes it.
            'outcome' => 'pending',
            'supplier_response' => null,
            'note' => $note,
            'triggered_by' => $triggeredBy,
        ]);
    }

    /**
     * ADR-106 decision 3: an admin confirmed the delivery by hand. Always a
     * success: a confirmed failure is not an attempt.
     */
    public function recordManualConfirmation(Order $locked, ?string $note, string $confirmedBy): void
    {
        OrderResendAttempt::query()->create([
            'order_id' => $locked->id,
            'attempt_type' => 'manual_confirm',
            'package_id' => $locked->package_id,
            'cost_price_sen' => $locked->cost_price,
            'standard_selling_price_sen' => $locked->standard_selling_price,
            'price_diff_sen' => null,
            'outcome' => 'success',
            'supplier_response' => $locked->supplier_response,
            'note' => $note,
            'triggered_by' => $confirmedBy,
        ]);
    }

    /** The failover or hold (ADR-147) whose automatic next attempt has not run yet, if any. */
    public function pendingFollowUp(Order $locked): ?OrderResendAttempt
    {
        return OrderResendAttempt::query()
            ->where('order_id', $locked->id)
            ->whereNull('order_delivery_leg_id')
            ->whereIn('attempt_type', [OrderFailoverService::FAILOVER, OrderFailoverService::HOLD])
            ->where('outcome', 'pending')
            ->latest('id')
            ->first();
    }

    /**
     * 2026-09-15 bugfix (Delivery Logs outcome bug A): a resend of a
     * `Pending`-outcome async order (Digiflazz rc=03) used to record its
     * `order_resend_attempts.outcome` as a hard 'failed' the moment the
     * resend's own fulfill() call returned — coercing "not yet resolved"
     * into "definitely failed" — and never revisited that row once the
     * real outcome later arrived via webhook, the scheduled reconcile
     * poll, or ADR-096's manual "Check from Supplier" button. All three
     * of those callers funnel through this same finalizePendingDelivery(),
     * so correcting the historical attempt row here (instead of in each
     * caller separately) keeps it accurate regardless of which one
     * actually resolved it.
     *
     * "The most recent still-pending attempt for this order" is
     * unambiguous, not a guess: `reference_number` is reused (never
     * regenerated) across every retry/resend of the same order
     * (ReferenceNumberService's own doc comment), and `assertResendable()`
     * blocks a NEW resend while the order is Pending — so at most one
     * order_resend_attempts row for a given order can genuinely be
     * "awaiting an async answer" at a time. A combo order never reaches
     * THIS method at all (OrderResendService::assertSameGamePackage()
     * rejects every combo resend, ADR-094 decision 10) — its `whereNull`
     * guard keeps it scoped to order-level rows regardless. A combo
     * DOES have its own leg-scoped counterpart now, closeLeg()
     * below, for the retryDelivery()/attemptLeg() path resend() can
     * never reach.
     *
     * ADR-106 decision 2 (2026-09-18): this query is entirely
     * type-agnostic (no `attempt_type` filter), so it keeps working
     * unchanged now that an `initial` attempt can also land on
     * `outcome=pending` (a first-ever call that happens to hit
     * Digiflazz's async rc=03) — `recordOrder()` below
     * writes that row, this method resolves it exactly like it always
     * resolved a resend's pending row. Still a genuine no-op for an
     * order whose very first attempt landed on a terminal outcome
     * (nothing pending to resolve).
     */
    public function closeOrder(int $orderId, string $outcome, mixed $supplierResponse): ?OrderResendAttempt
    {
        $attempt = OrderResendAttempt::query()
            ->where('order_id', $orderId)
            ->whereNull('order_delivery_leg_id')
            ->where('outcome', 'pending')
            ->latest('id')
            ->first();

        $attempt?->update(['outcome' => $outcome, 'supplier_response' => $supplierResponse]);

        return $attempt;
    }

    /**
     * ADR-106 addendum (2026-09-21) — the leg-scoped twin of
     * closeOrder() above: a combo leg's own `pending`
     * attempt row (written with the claim, ADR-103 decision 10) is
     * resolved here by whichever writer learns the outcome: the supplier
     * call itself, or finalizePendingDeliveryLeg() (webhook or poll). So
     * no leg leaves its attempt history stuck at `outcome=pending`.
     */
    public function closeLeg(int $legId, string $outcome, mixed $supplierResponse): void
    {
        OrderResendAttempt::query()
            ->where('order_delivery_leg_id', $legId)
            ->where('outcome', 'pending')
            ->latest('id')
            ->first()
            ?->update(['outcome' => $outcome, 'supplier_response' => $supplierResponse]);
    }
}
