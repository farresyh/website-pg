<?php

namespace App\Services\Fulfillment;

use App\Jobs\CheckSupplierDeliveryJob;
use App\Jobs\FulfillOrderJob;
use App\Models\Order;
use App\Models\OrderDeliveryLeg;
use App\Models\Supplier;
use App\Models\SupplierReference;
use App\Services\Accounting\SupplierFundingService;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\InvalidOrderTransitionException;
use App\Services\Order\OrderStatusService;
use App\Services\Order\ReferenceNumberService;
use App\Services\Supplier\Manual\SupplierGroupNotifier;
use App\Services\Supplier\SupplierAdapterFactory;
use App\Services\Supplier\SupplierOrderRequest;
use App\Services\Supplier\SupplierOutcome;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Orchestrates checkout COMPLETION — submitting a paid order to the
 * supplier and recording the outcome. Assumes payment_status is
 * already genuinely Paid (set by whatever verifies and processes the
 * payment-gateway webhook — that verification/idempotency check
 * happens before this is ever called, not inside it).
 *
 * ADR-026 (ORD-10): a duplicate_reference response — Gamevion's own
 * idempotency signal that a prior attempt for this reference_number
 * already reached them — routes straight to delivery_status=needs_review
 * instead of a plain failed, regardless of whether this call is a
 * fresh first attempt or a retry (ReconcilePendingDeliveriesCommand's
 * own re-dispatch included). No automated resolution is attempted
 * beyond that: Gamevion's check-status endpoint needs its own invoice
 * number, which duplicate_reference never supplies, and neither its
 * API nor its dashboard support a reference-number lookup (confirmed
 * live, see ADR-026's Context) — only an admin manually cross-checking
 * Gamevion's dashboard can resolve it (markDeliveredManually() below).
 */
final class OrderFulfillmentService
{
    public function __construct(
        private readonly OrderStatusService $orderStatus,
        private readonly ReferenceNumberService $referenceNumbers,
        private readonly SupplierAdapterFactory $supplierAdapters,
        private readonly SupplierFundingService $supplierFunding,
        private readonly OrderFailoverService $failover,
        private readonly DeliveryBooking $booking,
        private readonly DeliveryAttempts $attempts,
        private readonly LateSupplierResults $lateResults,
    ) {}

    /**
     * ADR-147 decisions 10 and 14: the next attempt of a requeued order runs
     * as a fresh job on the order's own lane, after the lock is released;
     * a hold's attempt is delayed to the end of the cutoff.
     */
    private function dispatchRequeued(Order $order, CarbonImmutable $at): void
    {
        $dispatch = FulfillOrderJob::dispatch($order);

        if ($at->isFuture()) {
            $dispatch->delay($at);
        }
    }

    /**
     * A webhook sender (Xendit's own docs call this out as expected
     * behavior) can deliver the same payment-confirmed event twice —
     * PAY-2 requires that this never causes duplicate supplier orders
     * or duplicate credit delivery. The Order row is re-read here
     * with lockForUpdate() inside a transaction (same pattern as
     * LedgerService::withdraw()/VoucherService::redeem()) so a second,
     * genuinely concurrent call blocks until the first commits, then
     * observes the already-advanced delivery_status and is rejected by
     * OrderStatusService's guard — never generates a second
     * reference_number or submits a second supplier order for the
     * same Order.
     *
     * $recordAttempt (ADR-106 addendum, 2026-09-21): OrderResendService::resend()
     * calls this internally after already writing its own, richer
     * `attempt_type=resend` row (package swap, live-cost reconciliation)
     * — passes false here so this method's own generic initial/retry
     * write never double-books the same attempt. Every other caller
     * (FulfillOrderJob — the webhook, checkout, reseller placement, both
     * reconciliation paths, and retryDelivery()'s plain retry) leaves
     * this at its true default, since none of them write a row of their
     * own.
     */
    public function fulfill(Order $order, ?string $triggeredBy = null, ?string $note = null, bool $recordAttempt = true): Order
    {
        // ADR-094 decision 7: a combo order (Order.package.is_combo)
        // diverts to its own leg-loop sub-flow before any of the
        // single-ref guards below — it has no supplier_product_ref/
        // supplier_id of its own to check (ADR-094 decision 3). Never
        // reached via OrderResendService::resend() (decision 10 rejects
        // every combo resend), so $recordAttempt has no combo case to
        // gate — not threaded through fulfillCombo().
        if ($order->isCombo()) {
            return $this->fulfillCombo($order, $triggeredBy, $note);
        }

        // ADR-083 decision 3 — captured here, written to the supplier
        // funding ledger only AFTER the transaction below commits (see
        // the bottom of this method). Stays null unless the Success
        // branch actually runs and the adapter reported a price.
        $drawdownPrice = null;
        $recoveryPollScheduled = false;

        // Phase 1 (2026-09-28 audit finding M-1 fix): every guard check,
        // reference resolution, and the NotStarted/Failed/NeedsReview ->
        // Processing transition — committed on its own, BEFORE the
        // supplier call. This used to share ONE transaction with phase 2
        // below, so a thrown exception on the supplier call (a real
        // ConnectionException on a slow/timing-out supplier included)
        // rolled EVERYTHING back — the reference and the Processing
        // write both undone. A retry then minted a brand-new reference
        // via resolve(null) (a non-null stored value is what makes reuse
        // possible at all), and if the supplier had actually processed
        // the first, now-orphaned attempt despite the timeout, the order
        // could be submitted and delivered a second time under the new
        // reference. Splitting phase 1 out means phase 2's catch block
        // (below) always finds the order already durably at Processing
        // with its reference already persisted, so it can transition to
        // NeedsReview — markNeedsReview() only accepts Processing/Failed/
        // Pending as the FROM state, which a full rollback would have
        // undone had this stayed one transaction.
        $started = DB::transaction(function () use ($order) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            // ADR-102 decision 1: the real, final defense-in-depth
            // check — everything upstream (OrderController's guards,
            // OrderResendService::assertResendable()) is a friendly
            // pre-check that can still go stale between "admin clicked
            // resend" and "this job actually acquired the row lock" (an
            // admin issuing a voucher/wallet-refund in that exact gap).
            // Checked inside the lock, before anything else, so a
            // resend can never deliver on top of compensation already
            // given regardless of which entry point raced which.
            if ($locked->isAlreadyCompensated()) {
                throw new OrderFulfillmentException(
                    "Order #{$locked->id} has already been compensated (voucher issued or wallet refunded) — refusing to fulfill",
                );
            }

            // ADR-147 decision 14: an order held through a supplier's cutoff
            // is not sent before the cutoff ends, whichever entry point runs
            // it (the delayed job, the reconcile sweep, an admin retry).
            if ($locked->fulfil_not_before?->isFuture()) {
                return null;
            }

            // ADR-102 2026-11-24 addendum, decision 9: the supplier reported a
            // late Success on an earlier reference, so the player may already
            // have the item. The automatic follow-up of a failover or hold is
            // not sent; it closes as Failed (never left NotStarted, which the
            // reconcile sweep would re-dispatch forever). An admin can still
            // resend, with the warning the 2026-11-15 addendum shows.
            if ($this->closesFollowUpAfterLateSuccess($locked)) {
                return null;
            }

            // ADR-106 decision 3 — captured BEFORE this call's own
            // update() advances delivery_status past NotStarted, so it
            // genuinely reflects "was this order's very first
            // fulfillment attempt" rather than re-deriving it later from
            // an already-mutated value. A resend/retry always arrives
            // here from Failed/NeedsReview/Pending, never NotStarted, so
            // this is false on every call except a true first attempt.
            $wasNotStarted = $locked->delivery_status === DeliveryStatus::NotStarted;

            // ORD-11's central guard: delivery may only start once
            // payment is genuinely paid. OrderStatusService throws
            // otherwise — the single most direct path to giving away
            // free game credits without confirmed payment, never
            // bypassed here.
            $processingStatus = $this->orderStatus->startDelivery($locked->payment_status, $locked->delivery_status);

            if ($locked->supplier_product_ref === null) {
                throw new OrderFulfillmentException(
                    "Order #{$locked->id} has no supplier_product_ref set — cannot submit to supplier",
                );
            }

            // ADR-031: one Package = one supplier, fixed at
            // package-curation/checkout time — resolved fresh on every
            // call (including a retry) rather than cached on this
            // service, since a resend (OrderResendService) can change
            // which supplier an order targets between attempts.
            if ($locked->supplier_id === null) {
                throw new OrderFulfillmentException(
                    "Order #{$locked->id} has no supplier_id set — cannot resolve a SupplierAdapter",
                );
            }

            // ORD-8, narrowed by ADR-102 decision 9: reused on every
            // retry EXCEPT one deliberate case — a resend initiated
            // from Failed always gets a fresh reference. Safe because
            // Failed (post decision 4) always means confirmed
            // non-delivery, so there's no ambiguity a fresh reference
            // could double up on; it also makes a package swap (ADR-017)
            // genuinely effective again, since a fresh reference is
            // never subject to the replay behavior a resubmitted
            // already-formed reference has. A resend from NeedsReview
            // keeps reusing the stored value unchanged (resolve()) —
            // reuse IS the safety mechanism there, so Digiflazz's/
            // Gamevion's own dedup on the same reference still protects
            // a genuinely-unknown-outcome order from a real double
            // delivery. Combo orders never reach this line (fulfillCombo()
            // diverts before it) — decision 9 excludes them, see ADR-103.
            $referenceNumber = $locked->delivery_status === DeliveryStatus::Failed
                ? $this->referenceNumbers->generate()
                : $this->referenceNumbers->resolve($locked->reference_number);

            // ADR-102 2026-10-05 addendum (rc correction): a reused stored
            // reference may already exist at the supplier, so this call
            // is a status check as much as an order.
            $resubmit = $locked->delivery_status !== DeliveryStatus::Failed && $locked->reference_number !== null;

            // ADR-102 2026-11-05 addendum: past the supplier's window the
            // stored reference is unknown to it, so a re-submit would buy again.
            if ($resubmit && ! $locked->sameReferenceWithinWindow()) {
                throw new OrderFulfillmentException(
                    "Order #{$locked->id} is too old to re-submit with the same reference; use Confirm Failed",
                );
            }

            // ADR-014: extends whatever context the caller already set
            // (order_number, from the webhook/job) with the ORD-8 key
            // Gamevion itself is called with — the two together are
            // what a support conversation ("customer's order didn't
            // arrive") and a raw Gamevion dashboard lookup have in
            // common.
            Log::withContext(['reference_number' => $referenceNumber]);

            // ADR-126 decision 10: a joki attempt after a failed one waits
            // for a penjoki again (its package's supplier, the pool), never
            // back on the penjoki who failed it. Its cost is the agreed
            // payout and is not touched.
            $restartSupplierId = $locked->isJoki() && in_array($locked->delivery_status, [DeliveryStatus::Failed, DeliveryStatus::NeedsReview], true)
                ? $locked->package?->supplier_id
                : null;

            $locked->update([
                'reference_number' => $referenceNumber,
                'delivery_status' => $processingStatus->value,
                ...($restartSupplierId !== null ? ['supplier_id' => $restartSupplierId] : []),
            ]);

            // ADR-102 2026-11-24 addendum, decision 3: committed with the
            // reference, before the supplier sees it.
            SupplierReference::register($locked->supplier_id, $referenceNumber, $locked->id, null, $locked->supplier_product_ref);

            return [$referenceNumber, $wasNotStarted, $resubmit];
        });

        if ($started === null) {
            Log::info('Fulfillment not sent now: held until its supplier cutoff ends, or its follow-up closed after a late success');

            return $order->fresh();
        }

        [$referenceNumber, $wasNotStarted, $resubmit] = $started;
        $requeueAt = null;

        // Phase 2: the actual supplier call and outcome handling, in its
        // own transaction so a thrown exception here rolls back only
        // this phase's own writes, never phase 1's already-committed
        // Processing/reference state.
        try {
            $delivered = DB::transaction(function () use ($order, $referenceNumber, $wasNotStarted, $resubmit, &$drawdownPrice, &$recoveryPollScheduled, &$requeueAt, $triggeredBy, $note, $recordAttempt) {
                $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

                $adapter = $this->supplierAdapters->for($locked->supplier);

                $result = $adapter->createOrder(new SupplierOrderRequest(
                    productRef: $locked->supplier_product_ref,
                    referenceNumber: $referenceNumber,
                    playerId: $locked->player_id,
                    serverId: $locked->server_id,
                    customerPhone: $locked->customer_phone,
                    // ADR-097 decision 15 — Digiflazz-specific, ignored by
                    // every other adapter.
                    customerNoSeparator: $locked->game?->customerNoSeparatorOverride(),
                    orderId: $locked->id,
                    resubmit: $resubmit,
                ));

                // ADR-032: branches on the adapter's normalized outcome,
                // never on raw success/failure alone — a Pending response
                // (async supplier, e.g. Digiflazz) is neither a clean
                // delivery nor a rejection, and must never be mistaken for
                // either.
                if ($result->outcome === SupplierOutcome::Pending) {
                    $locked->update([
                        'delivery_status' => $this->orderStatus->markPending($locked->delivery_status)->value,
                        'supplier_response' => $result->data,
                    ]);

                    if ($recordAttempt) {
                        $this->attempts->recordOrder($locked, $wasNotStarted, $triggeredBy, $note);
                    }

                    Log::info('Delivery pending — awaiting async supplier confirmation', [
                        'supplier_response' => $result->data,
                    ]);

                    $this->postToManualSupplierAfterCommit($locked);

                    return $locked->fresh();
                }

                if ($result->outcome === SupplierOutcome::Failure) {
                    // ADR-026 / ADR-098, reclassified by ADR-102 decision 4:
                    // needs_review is narrowed to a GENUINELY unknown
                    // outcome — unsafe to resubmit with the same reference
                    // AND not a confirmed Gagal. Gamevion's 409/
                    // duplicate_reference is exactly that (unsafe, not
                    // confirmed) and still routes here unchanged. Digiflazz's
                    // own 20-code "Terbentuk Transaksi=Ya" table used to
                    // route here too, but that was ADR-098's own modeling
                    // flaw: Digiflazz's `status` field already told the
                    // platform the definitive outcome (Gagal) for those
                    // codes — "can't safely resubmit" isn't the same fact
                    // as "outcome unknown". A confirmed Gagal now always
                    // reaches Failed instead, whether or not resubmitting
                    // is unsafe, so Issue Voucher is available immediately
                    // instead of needing a Confirm-Failed detour first.
                    $requiresManualReview = $result->resendUnsafeWithSameReference && ! $result->outcomeConfirmedFailed;
                    $supplierResponse = ['error_code' => $result->errorCode, 'error_message' => $result->errorMessage];

                    // ADR-102 addendum (2026-09-29): ambiguous on a supplier
                    // whose same-ref re-submit replays the outcome → Pending,
                    // auto-polled with this same reference, not an admin.
                    $attemptRecorded = false;

                    if ($requiresManualReview && $this->resubmitReplaysOutcome($locked)) {
                        $this->parkAmbiguousAsPending($locked, $supplierResponse);
                        $recoveryPollScheduled = true;
                    } elseif ($requiresManualReview) {
                        $locked->update([
                            'delivery_status' => $this->orderStatus->markNeedsReview($locked->delivery_status)->value,
                            'supplier_response' => $supplierResponse,
                        ]);
                    } else {
                        // ADR-147 decision 10: a confirmed Gagal decides failover
                        // or hold before Failed is ever written. The refused
                        // attempt is recorded first, against the package it was
                        // sent as. An admin's own package resend ($recordAttempt
                        // false) is never swapped behind their back.
                        $locked->update(['supplier_response' => $supplierResponse]);

                        if ($recordAttempt) {
                            $this->attempts->recordOrder($locked, $wasNotStarted, $triggeredBy, $note);
                            $attemptRecorded = true;
                            $requeueAt = $this->failover->requeue($locked, $result->errorCode, $supplierResponse);
                        }

                        if ($requeueAt === null) {
                            $locked->update(['delivery_status' => $this->orderStatus->markDeliveryFailed($locked->delivery_status)->value]);
                        }
                    }

                    if ($recordAttempt && ! $attemptRecorded) {
                        $this->attempts->recordOrder($locked, $wasNotStarted, $triggeredBy, $note);
                    }

                    // ADR-014: the one line a file-log admin actually needs
                    // to notice without watching the Admin Orders screen —
                    // a business-level failure (this branch) never throws,
                    // so without this line it would be silent until someone
                    // looks. Grep by reference_number/order_number to find
                    // the matching webhook/job lines for full context.
                    Log::warning(match (true) {
                        $requeueAt !== null => 'Delivery refused — sent again automatically',
                        $recoveryPollScheduled => 'Delivery ambiguous — Pending, auto-polling with the same reference',
                        $requiresManualReview => 'Delivery ambiguous — needs manual review',
                        default => 'Delivery failed',
                    }, [
                        'error_code' => $result->errorCode,
                        'error_message' => $result->errorMessage,
                    ]);

                    return $locked->fresh();
                }

                // ADR-111 decision 2/3: real per-transaction cost, captured
                // regardless of the feature flag; only USED to recompute
                // platform_profit when the flag is enabled (decision 8).
                // Closes this branch's own gap ADR-111's Context called out
                // as the biggest latent one — a plain successful delivery
                // (first attempt or retry) never reconciled platform_profit
                // against anything beyond the checkout-time catalog estimate.
                $realCostPriceSen = $this->booking->realCostSen($result->data, $locked->supplier);

                $locked->update($this->booking->deliveredColumns(
                    $locked,
                    $this->orderStatus->markDelivered($locked->delivery_status),
                    $result->data['supplier_ref'] ?? null,
                    $result->data,
                    $realCostPriceSen,
                ));

                if ($recordAttempt) {
                    $this->attempts->recordOrder($locked, $wasNotStarted, $triggeredBy, $note);
                }

                // ADR-024 decision #6 — both payment and delivery succeeded,
                // the third and final outcome of the voucher-redemption
                // three-outcome model: any reserved redemption this order
                // made is now permanent, never restored. No-op if this
                // order never used a voucher.
                $this->booking->book($locked);

                if (isset($result->data['price'])) {
                    $drawdownPrice = (float) $result->data['price'];
                }

                return $locked->fresh();
            });
        } catch (Throwable $e) {
            // 2026-09-28 audit finding M-1: we genuinely don't know
            // whether the supplier received this order before things
            // broke, so the safe default mirrors attemptLeg()'s
            // identical reasoning for combo legs — NeedsReview, never
            // Failed (Failed implies "nothing happened, safe to retry
            // from scratch," which isn't a safe assumption here). A
            // subsequent resend reuses the SAME reference (ADR-102
            // decision 9's NeedsReview carve-out) — if the supplier
            // really did see it, its own dedup on that reference is
            // what actually prevents a second delivery.
            Log::error('Delivery attempt threw unexpectedly — marking NeedsReview rather than stranding the order at Processing', [
                'order_id' => $order->id,
                'exception' => $e->getMessage(),
            ]);

            $delivered = DB::transaction(function () use ($order, $wasNotStarted, $triggeredBy, $note, $recordAttempt, $e, &$recoveryPollScheduled) {
                $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

                // Same race-guard as attemptLeg()'s own catch handler —
                // a different, faster concurrent attempt already
                // resolved this order (Delivered) or has it in flight
                // with a supplier that hasn't confirmed yet (Pending)
                // while this attempt was still failing; never overwrite
                // either.
                if (in_array($locked->delivery_status, [DeliveryStatus::Delivered, DeliveryStatus::Pending], true)) {
                    return $locked;
                }

                $supplierResponse = ['error_message' => 'Delivery attempt failed unexpectedly: '.$e->getMessage()];

                if ($this->resubmitReplaysOutcome($locked)) {
                    // ADR-102 addendum (2026-09-29) — see the Failure branch.
                    $this->parkAmbiguousAsPending($locked, $supplierResponse);
                    $recoveryPollScheduled = true;
                } else {
                    $locked->update([
                        'delivery_status' => $this->orderStatus->markNeedsReview($locked->delivery_status)->value,
                        'supplier_response' => $supplierResponse,
                    ]);
                }

                if ($recordAttempt) {
                    $this->attempts->recordOrder($locked, $wasNotStarted, $triggeredBy, $note);
                }

                return $locked->fresh();
            });
        }

        if ($drawdownPrice !== null) {
            $this->supplierFunding->recordOrderDrawdown($delivered, $drawdownPrice);
        }

        if ($recoveryPollScheduled) {
            $this->scheduleRecoveryPoll($delivered);
        }

        if ($requeueAt !== null) {
            $this->dispatchRequeued($delivered, $requeueAt);
        }

        return $delivered;
    }

    /**
     * ADR-102 2026-11-24 addendum, decision 9: true when $locked is waiting on
     * the automatic follow-up of a failover or hold (its pending row, ADR-147)
     * and the supplier reported a late Success for this order. The follow-up
     * is then closed as Failed instead of sent. Under the caller's order lock.
     */
    private function closesFollowUpAfterLateSuccess(Order $locked): bool
    {
        $followUp = $this->attempts->pendingFollowUp($locked);

        if ($followUp === null || ! $locked->lateSupplierResults()->where('outcome', SupplierOutcome::Success->value)->exists()) {
            return false;
        }

        $processing = $this->orderStatus->startDelivery($locked->payment_status, $locked->delivery_status);
        $locked->update(['delivery_status' => $this->orderStatus->markDeliveryFailed($processing)->value]);
        $followUp->update([
            'outcome' => 'failed',
            'note' => trim(($followUp->note ?? '').' Not sent: the supplier reported a late success on an earlier reference.'),
        ]);

        Log::warning('Automatic follow-up not sent: the supplier reported a late success on an earlier reference; the order is Failed', [
            'attempt_type' => $followUp->attempt_type,
        ]);

        return true;
    }

    /**
     * ADR-094 decision 7: the combo counterpart to fulfill()'s
     * single-supplier-call path. Three short, separately-committed
     * steps rather than one transaction spanning the whole order —
     * holding lockForUpdate() across up to 3 outbound HTTP round-trips
     * (decision 20's leg cap) would be the exact lock-contention class
     * ADR-077 already fixed once in production:
     *
     *  1. Advance the order to Processing and seed `order_delivery_legs`
     *     from `package->components` on the first attempt only (a retry
     *     finds its legs already there and reuses them — decision 7's
     *     idempotent-by-construction leg loop).
     *  2. Attempt every not-yet-terminal leg exactly once, in `leg_number`
     *     order: a committed claim, then one locked supplier call
     *     (attemptLeg(), ADR-103 2026-11-07 addendum).
     *  3. Aggregate the legs' resulting statuses into the order's own
     *     delivery_status (resolveComboOutcome()).
     */
    private function fulfillCombo(Order $order, ?string $triggeredBy = null, ?string $note = null): Order
    {
        DB::transaction(function () use ($order) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            // ADR-102 decision 1 — see fulfill()'s identical guard for
            // the full reasoning; the combo path needs the same
            // final-defense check inside its own lock.
            if ($locked->isAlreadyCompensated()) {
                throw new OrderFulfillmentException(
                    "Order #{$locked->id} has already been compensated (voucher issued or wallet refunded) — refusing to fulfill",
                );
            }

            // ADR-103 decision 16: past the same-reference window a combo sends
            // nothing, not even under a fresh reference. The window counts
            // from the order's age, so a leg killed mid-call there would age
            // out at once and reach Confirm Failed without being asked about.
            if (! $locked->sameReferenceWithinWindow()) {
                throw new OrderFulfillmentException(
                    "Order #{$locked->id} is too old to re-submit with the same reference; use Confirm Failed",
                );
            }

            $processingStatus = $this->orderStatus->startDelivery($locked->payment_status, $locked->delivery_status);
            $referenceNumber = $this->referenceNumbers->resolve($locked->reference_number);

            Log::withContext(['reference_number' => $referenceNumber]);

            $locked->update([
                'reference_number' => $referenceNumber,
                'delivery_status' => $processingStatus->value,
            ]);

            if (! OrderDeliveryLeg::query()->where('order_id', $locked->id)->exists()) {
                $this->seedDeliveryLegs($locked);
            }
        });

        $order = $order->fresh();

        $legs = OrderDeliveryLeg::query()->where('order_id', $order->id)->orderBy('leg_number')->get();
        $parkedForRecovery = false;

        foreach ($legs as $leg) {
            $parkedForRecovery = $this->attemptLeg($order, $leg, $triggeredBy, $note) || $parkedForRecovery;
        }

        $resolved = $this->resolveComboOutcome($order);

        // ADR-102 addendum (2026-09-29): a leg parked at Pending by the
        // replay-safe rule gets its first poll in ~2 minutes rather than
        // waiting for the 15-minute sweep.
        if ($parkedForRecovery) {
            $this->scheduleRecoveryPoll($resolved);
        }

        return $resolved;
    }

    /**
     * ADR-094 decision 1/4: one row per real leg — `package_components`
     * quantity > 1 (a repeated component) expands into that many leg
     * rows here, not a single row with a multiplier, so each one gets
     * its own `leg_number`/idempotency key/supplier_reference.
     */
    private function seedDeliveryLegs(Order $order): void
    {
        $legNumber = 1;

        foreach ($order->package->components as $component) {
            $quantity = (int) $component->pivot->quantity;

            for ($i = 0; $i < $quantity; $i++) {
                OrderDeliveryLeg::query()->create([
                    'order_id' => $order->id,
                    'component_package_id' => $component->id,
                    'supplier_id' => $component->supplier_id,
                    'leg_number' => $legNumber,
                    'status' => DeliveryStatus::NotStarted->value,
                    // ADR-107 decision 1 — frozen at the one moment this
                    // leg is created (checkout, synchronous inside
                    // fulfillCombo()'s first pass); feeds decision 4's
                    // partial-combo voucher apportionment. Each expanded
                    // leg already represents one unit (the quantity loop
                    // above), so this is the component's own per-unit
                    // price, never multiplied by $quantity.
                    'selling_price_sen' => $component->standard_selling_price,
                ]);

                $legNumber++;
            }
        }
    }

    /**
     * ADR-094 decision 7/26 (idempotency key): one real supplier call,
     * one leg row updated. `{reference_number}-L{n}` extends ORD-8.
     *
     * ADR-103 2026-11-07 addendum, decisions 10-12: the two phases
     * fulfill() has. claimLeg() commits the reference, Processing and a
     * pending attempt row first, so a killed worker leaves a leg that says
     * "sent, outcome unknown" under the reference it really used. Only
     * then the supplier call, in its own transaction, order then leg. The
     * claim stays outside the try: an exception there has sent nothing, so
     * it must not park a leg as if it had.
     *
     * Returns true when the leg was parked for an automatic poll.
     */
    private function attemptLeg(Order $order, OrderDeliveryLeg $leg, ?string $triggeredBy = null, ?string $note = null): bool
    {
        $claim = $this->claimLeg($order, $leg, $triggeredBy, $note);

        if ($claim === null) {
            return false;
        }

        [$legReferenceNumber, $resubmit] = $claim;
        $legId = $leg->id;
        $drawdownPrice = null;
        $parked = false; // ADR-102 addendum (2026-09-29): true when the replay-safe rule parked this leg at Pending

        try {
            DB::transaction(function () use ($order, $legId, $legReferenceNumber, $resubmit, &$drawdownPrice, &$parked) {
                Order::query()->lockForUpdate()->findOrFail($order->id);
                $lockedLeg = OrderDeliveryLeg::query()->lockForUpdate()->findOrFail($legId);

                $component = $lockedLeg->componentPackage;
                $adapter = $this->supplierAdapters->for($component->supplier);

                $result = $adapter->createOrder(new SupplierOrderRequest(
                    productRef: $component->supplier_package_ref,
                    referenceNumber: $legReferenceNumber,
                    playerId: $order->player_id,
                    serverId: $order->server_id,
                    customerPhone: $order->customer_phone,
                    // ADR-097 decision 15/14 — `$order->game`, not the
                    // leg's component's own game: a combo's components
                    // are enforced same-game at save time
                    // (StoreComboPackageRequest), so they're identical
                    // anyway, and $order already carries it.
                    customerNoSeparator: $order->game?->customerNoSeparatorOverride(),
                    orderId: $order->id,
                    resubmit: $resubmit,
                ));

                if ($result->outcome === SupplierOutcome::Pending) {
                    $lockedLeg->update(['status' => DeliveryStatus::Pending->value]);

                    $this->attempts->closeLeg($lockedLeg->id, 'pending', $result->data);

                    Log::info('Combo leg pending — awaiting async supplier confirmation', ['leg_id' => $lockedLeg->id]);

                    return;
                }

                if ($result->outcome === SupplierOutcome::Failure) {
                    $attemptData = ['error_code' => $result->errorCode, 'error_message' => $result->errorMessage];

                    // ADR-098 / ADR-102 decision 4 — same split-flag
                    // routing fulfill()'s own Failure branch uses.
                    if ($result->resendUnsafeWithSameReference && ! $result->outcomeConfirmedFailed) {
                        // ADR-103 decision 2: the flag feeds decision 8's
                        // OR-rollup, and only a NeedsReview leg needs it.
                        $parked = $this->parkUnknownLeg($lockedLeg, $result->errorMessage, $attemptData, ['resend_unsafe_with_same_reference' => true]);

                        Log::warning('Combo leg ambiguous — outcome unknown', ['leg_id' => $lockedLeg->id, 'error_code' => $result->errorCode, 'parked_for_poll' => $parked]);

                        return;
                    }

                    $lockedLeg->update(['status' => DeliveryStatus::Failed->value, 'failure_reason' => $result->errorMessage]);

                    $this->attempts->closeLeg($lockedLeg->id, 'failed', $attemptData);

                    Log::warning('Combo leg failed', ['leg_id' => $lockedLeg->id] + $attemptData);

                    return;
                }

                // ADR-111 decision 2 — the leg-scoped twin of fulfill()'s
                // own capture; no order-level platform_profit recompute
                // here (that's resolveComboOutcome()'s job, once every
                // leg has settled).
                $realLegCostPriceSen = $this->booking->realCostSen($result->data, $component->supplier);

                $lockedLeg->update([
                    'status' => DeliveryStatus::Delivered->value,
                    'supplier_reference' => $result->data['supplier_ref'] ?? null,
                    'delivered_at' => now(),
                    'real_cost_price_sen' => $realLegCostPriceSen,
                ]);

                $this->attempts->closeLeg($lockedLeg->id, 'success', $result->data);

                if (isset($result->data['price'])) {
                    $drawdownPrice = (float) $result->data['price'];
                }
            });
        } catch (Throwable $e) {
            // We don't know whether the supplier received this leg's
            // request before things broke, so it is never Failed (Failed
            // means "safe to retry from scratch"). Deliberately not wrapping
            // recordOrderDrawdown() below: it runs after a real Delivered
            // commit, so a failure there is a bookkeeping concern, never a
            // reason to relabel a delivery that succeeded.
            Log::error('Combo leg attempt threw unexpectedly — outcome unknown', [
                'leg_id' => $legId,
                'exception' => $e->getMessage(),
            ]);

            DB::transaction(function () use ($order, $legId, $e, &$parked) {
                Order::query()->lockForUpdate()->findOrFail($order->id);
                $lockedLeg = OrderDeliveryLeg::query()->lockForUpdate()->findOrFail($legId);

                if ($lockedLeg->status === DeliveryStatus::Processing) {
                    $parked = $this->parkUnknownLeg($lockedLeg, 'Delivery attempt failed unexpectedly: '.$e->getMessage(), ['error_message' => $e->getMessage()]);
                }
            });

            return $parked;
        }

        if ($drawdownPrice !== null) {
            $this->supplierFunding->recordOrderDrawdown($order, $drawdownPrice, $leg->fresh());
        }

        return $parked;
    }

    /**
     * ADR-103 decision 10: the committed half of an attempt. Delivered,
     * Pending and Processing legs are already owned, so never re-submitted;
     * anything else gets one attempt this pass.
     *
     * The reference follows decision 3 (ADR-102 decision 9 at leg
     * granularity): NotStarted keeps its derived value, Failed mints a fresh
     * one (decision 4's ULID suffix; this leg is confirmed non-delivered),
     * NeedsReview reuses the stored value (the double-delivery protection).
     * ADR-102 2026-10-05 addendum (rc correction): `resubmit` is decided from
     * the status before this claim overwrites it.
     *
     * @return array{0: string, 1: bool}|null reference and resubmit; null when the leg needs no attempt
     */
    private function claimLeg(Order $order, OrderDeliveryLeg $leg, ?string $triggeredBy, ?string $note): ?array
    {
        return DB::transaction(function () use ($order, $leg, $triggeredBy, $note) {
            Order::query()->lockForUpdate()->findOrFail($order->id);
            $lockedLeg = OrderDeliveryLeg::query()->lockForUpdate()->findOrFail($leg->id);

            if (in_array($lockedLeg->status, [DeliveryStatus::Delivered, DeliveryStatus::Pending, DeliveryStatus::Processing], true)) {
                return null;
            }

            $wasLegNotStarted = $lockedLeg->status === DeliveryStatus::NotStarted;
            $resubmit = $lockedLeg->status !== DeliveryStatus::Failed && $lockedLeg->reference_number !== null;

            $legReferenceNumber = match ($lockedLeg->status) {
                DeliveryStatus::Failed => "{$order->reference_number}-L{$lockedLeg->leg_number}-".Str::ulid(),
                DeliveryStatus::NeedsReview => $lockedLeg->reference_number,
                default => $lockedLeg->reference_number ?? "{$order->reference_number}-L{$lockedLeg->leg_number}",
            };

            Log::withContext(['reference_number' => $legReferenceNumber]);

            $lockedLeg->update(['reference_number' => $legReferenceNumber, 'status' => DeliveryStatus::Processing->value]);

            // ADR-102 2026-11-24 addendum, decision 3: the supplier and SKU attemptLeg() sends with.
            $component = $lockedLeg->componentPackage;
            SupplierReference::register($component->supplier_id, $legReferenceNumber, $order->id, $lockedLeg->id, $component->supplier_package_ref);

            $this->attempts->openLeg($lockedLeg, $wasLegNotStarted, $triggeredBy, $note);

            return [$legReferenceNumber, $resubmit];
        });
    }

    /**
     * ADR-103 decision 12: the one rule for a leg whose outcome is unknown.
     * A replay-safe supplier is polled with the same reference (ADR-102
     * addendum 2026-09-29), anything else waits for an admin. Either way the
     * reference stays. Caller holds the order and leg locks. Returns true
     * when the leg was parked for a poll.
     *
     * @param  array<string, mixed>  $attemptData
     * @param  array<string, mixed>  $reviewColumns
     */
    private function parkUnknownLeg(OrderDeliveryLeg $lockedLeg, ?string $reason, array $attemptData, array $reviewColumns = []): bool
    {
        if (SupplierAdapterFactory::resubmitReplaysOutcome($lockedLeg->componentPackage?->supplier)) {
            $lockedLeg->update(['status' => DeliveryStatus::Pending->value]);

            $this->attempts->closeLeg($lockedLeg->id, 'pending', $attemptData + ['auto_recovery' => self::AUTO_RECOVERY_NOTE]);

            return true;
        }

        $lockedLeg->update(['status' => DeliveryStatus::NeedsReview->value, 'failure_reason' => $reason] + $reviewColumns);

        $this->attempts->closeLeg($lockedLeg->id, 'failed', $attemptData);

        return false;
    }

    /**
     * ADR-103 decision 13: an order at Processing always means a live pass,
     * so a stale one (the worker died) is moved out here, in one transaction:
     * every in-flight leg parked, the order to Pending or NeedsReview, then
     * the same rollup as everywhere else. All delivered gives Delivered with
     * profit credited; a leg in flight is polled with its reference; a leg
     * never tried waits for an admin's Retry (founder's call: no automatic
     * path buys it). A no-op on any other status.
     */
    public function recoverDeadComboPass(Order $order): Order
    {
        $recovered = DB::transaction(function () use ($order) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($locked->delivery_status !== DeliveryStatus::Processing) {
                return $locked;
            }

            $legs = OrderDeliveryLeg::query()->where('order_id', $locked->id)->with('componentPackage.supplier')->lockForUpdate()->get();

            foreach ($legs->where('status', DeliveryStatus::Processing) as $leg) {
                $this->parkUnknownLeg($leg, 'Worker stopped mid-delivery', ['error_message' => 'Worker stopped mid-delivery']);
            }

            Log::withContext(['order_number' => $locked->order_number]);
            Log::warning('Delivery reconciliation: stale combo pass recovered', ['legs' => $legs->map(fn (OrderDeliveryLeg $leg) => $leg->status->value)->all()]);

            $locked->update(['delivery_status' => $legs->contains('status', DeliveryStatus::Pending)
                ? $this->orderStatus->markPending($locked->delivery_status)->value
                : $this->orderStatus->markNeedsReview($locked->delivery_status)->value]);

            return $this->resolveComboOutcome($locked);
        });

        if ($recovered->delivery_status === DeliveryStatus::Pending) {
            $this->scheduleRecoveryPoll($recovered);
        }

        return $recovered;
    }

    /**
     * ADR-103 decision 14: applies DeliveryStatus::comboRollup() to the
     * order and runs what each outcome owes. The rule itself lives there;
     * this is its side effects.
     *
     * Two guards first. A terminal order is left alone. An order at
     * Processing with a leg not yet final is left alone too: its pass still
     * owns it, so a webhook that lands mid-pass records its leg and nothing
     * more, and the pass's own end decides (a dead pass: recoverDeadComboPass()).
     *
     * Delivered: ADR-107 decision 2 reconciles `platform_profit` once, here,
     * as a money-conservation residual (`selling_price (frozen) − Σ leg cost −
     * affiliate_profit`, ADR-105 decision 8's identity across legs).
     * `affiliate_profit` keeps its checkout value. Profit credits once and any
     * reserved voucher commits once, order-level, not per leg (ORD-9).
     * Failed: nothing delivered, Resend Delivery retries normally.
     * PartiallyDelivered: ADR-094 decision 28, settled by an admin with a
     * formula (OrderSettlementService), which credits the profit then.
     *
     * Callable from Processing (a pass, webhook or poll), Pending or
     * NeedsReview (a webhook or poll, or recovery), so each transition
     * dispatches to whichever of markDelivered()/finalizePendingSuccess()
     * (or markDeliveryFailed()/finalizePendingFailure()) matches.
     */
    private function resolveComboOutcome(Order $order): Order
    {
        return DB::transaction(function () use ($order) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            // componentPackage:cost_price eager-loaded here (not a
            // separate query below) — ADR-107 decision 2 needs each
            // leg's live cost at exactly this moment, and a
            // query-builder pluck() would bypass the model's enum cast
            // anyway (real models needed so `status` compares against
            // DeliveryStatus below, not a bare string).
            $legs = OrderDeliveryLeg::query()->where('order_id', $locked->id)->with('componentPackage:id,cost_price')->get();
            $statuses = $legs->pluck('status');

            if (in_array($locked->delivery_status, [DeliveryStatus::Delivered, DeliveryStatus::Failed, DeliveryStatus::PartiallyDelivered], true)) {
                return $locked->fresh();
            }

            if ($locked->delivery_status === DeliveryStatus::Processing
                && $statuses->contains(fn (DeliveryStatus $status) => in_array($status, [DeliveryStatus::NotStarted, DeliveryStatus::Processing], true))) {
                return $locked->fresh();
            }

            // ADR-102 2026-10-05 addendum, decision 7: NeedsReview is the
            // other "awaiting the supplier" state a late leg result can
            // arrive in, so it exits the same way Pending does.
            $enteringFromSupplierWait = in_array($locked->delivery_status, [DeliveryStatus::Pending, DeliveryStatus::NeedsReview], true);
            $outcome = DeliveryStatus::comboRollup($statuses);

            if ($outcome === DeliveryStatus::Pending) {
                // Only Processing→Pending is a real transition; markPending()
                // accepts nothing else, and an order already waiting stays.
                if (! $enteringFromSupplierWait) {
                    $locked->update(['delivery_status' => $this->orderStatus->markPending($locked->delivery_status)->value]);
                }

                return $locked->fresh();
            }

            if ($outcome === DeliveryStatus::NeedsReview) {
                if ($locked->delivery_status !== DeliveryStatus::NeedsReview) {
                    $locked->update(['delivery_status' => $this->orderStatus->markNeedsReview($locked->delivery_status)->value]);
                }

                return $locked->fresh();
            }

            if ($outcome === DeliveryStatus::Delivered) {
                $newStatus = $enteringFromSupplierWait
                    ? $this->orderStatus->finalizePendingSuccess($locked->delivery_status)
                    : $this->orderStatus->markDelivered($locked->delivery_status);

                // ADR-107 decision 2, cost input widened by ADR-111
                // decision 3: real per-transaction cost (decision 2's
                // leg-level capture, falling back to this leg's own live
                // catalog cost only if ITS real cost is missing — a
                // genuinely unavailable FX rate at that one leg's delivery
                // moment, decision 6). Never a frozen snapshot — there
                // isn't one for cost, only `selling_price_sen` (decision 1).
                $costTotal = (int) $legs->sum(fn (OrderDeliveryLeg $leg) => $leg->costSen());
                $reconciledPlatformProfit = Order::residualProfit($locked->selling_price, $costTotal, $locked->affiliate_profit);

                // Decision 3: never block delivery over this — a combo
                // can finalize via webhook/scheduled poll with no admin
                // present to supply an override reason (ADR-105 decision
                // 4's gate is deliberately NOT reused here). The order
                // still delivers, the (possibly negative) figure is
                // recorded as-is, and ADR-111 decision 7's persisted
                // `profit_reconciled_flagged` (any negative result, OR a
                // material drift from the pre-reconciliation estimate —
                // both universal, not combo-only any more) is the
                // after-the-fact signal an admin needs to actually
                // notice it — the UI-facing half of the same signal.
                $flagged = $this->booking->isDriftFlagged($locked->platform_profit, $reconciledPlatformProfit, $locked->selling_price);

                if ($flagged) {
                    Log::warning('Combo order platform profit reconciled negative or drifted materially on final delivery', [
                        'order_id' => $locked->id,
                        'reconciled_platform_profit' => $reconciledPlatformProfit,
                        'cost_total' => $costTotal,
                        'affiliate_profit' => $locked->affiliate_profit,
                        'frozen_selling_price' => $locked->selling_price,
                    ]);
                }

                $locked->update([
                    'delivery_status' => $newStatus->value,
                    'delivered_at' => now(),
                    'platform_profit' => $reconciledPlatformProfit,
                    'profit_reconciled_flagged' => $flagged,
                ]);

                $this->booking->book($locked);

                return $locked->fresh();
            }

            if ($outcome === DeliveryStatus::Failed) {
                $newStatus = $enteringFromSupplierWait
                    ? $this->orderStatus->finalizePendingFailure($locked->delivery_status)
                    : $this->orderStatus->markDeliveryFailed($locked->delivery_status);

                $locked->update(['delivery_status' => $newStatus->value]);

                return $locked->fresh();
            }

            // ADR-094 decision 28: a known outcome, its own terminal status.
            // No profit credit here: it's credited at settlement (decision
            // 35), the same as a Failed order.
            $locked->update(['delivery_status' => $this->orderStatus->markPartiallyDelivered($locked->delivery_status)->value]);

            return $locked->fresh();
        });
    }

    /**
     * ADR-094 decision 7 (Phase 3b): the leg-level counterpart to
     * finalizePendingDelivery() — reached by DigiflazzWebhookController
     * (primary, after parsing the -L{n} suffix) or
     * CheckSupplierDeliveryJob's combo branch (poll backup), never
     * called directly from fulfillCombo() itself. $outcome must be
     * Success or Failure, same restriction finalizePendingDelivery()
     * itself enforces.
     *
     * Idempotent by construction: OrderStatusService::finalizePendingSuccess()/
     * finalizePendingFailure() both require the LEG to currently be
     * Pending, so a duplicate webhook delivery for the same leg observes
     * the already-advanced state and throws InvalidOrderTransitionException
     * — same guard finalizePendingDelivery() already relies on at the
     * order level, reused here unchanged since both operate on a plain
     * DeliveryStatus value.
     */
    public function finalizePendingDeliveryLeg(OrderDeliveryLeg $leg, SupplierOutcome $outcome, ?string $supplierRef = null, mixed $supplierResponse = null, bool $resendUnsafeWithSameReference = false, bool $outcomeConfirmedFailed = false): Order
    {
        if ($outcome === SupplierOutcome::Pending) {
            throw new OrderFulfillmentException(
                "finalizePendingDeliveryLeg() cannot be called with outcome=pending for leg #{$leg->id} — a Pending leg is not yet finalized",
            );
        }

        $order = $leg->order;
        $drawdownPrice = null;

        // ADR-102 2026-10-05 addendum, decision 7: the leg and the order
        // roll-up commit together, so a leg is never saved Delivered with
        // its order left behind. The order is locked first — the same
        // order-then-legs sequence confirmComboLegsFailed() uses.
        $lateResult = null;
        $contradicted = false;

        $resolved = DB::transaction(function () use ($order, $leg, $outcome, $supplierRef, $supplierResponse, $resendUnsafeWithSameReference, $outcomeConfirmedFailed, &$drawdownPrice, &$lateResult, &$contradicted) {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
            $lockedLeg = OrderDeliveryLeg::query()->lockForUpdate()->findOrFail($leg->id);

            Log::withContext(['order_delivery_leg_id' => $lockedLeg->id, 'leg_number' => $lockedLeg->leg_number]);

            // Decision 3, leg form: no evidence column on a leg, so log only.
            if (LateSupplierResults::contradicts($lockedLeg->status, $outcome)) {
                $lateResult = $this->lateResults->record($lockedOrder, $lockedLeg, $outcome, $supplierResponse);
                $contradicted = true;

                return $lockedOrder;
            }

            if ($outcome === SupplierOutcome::Success) {
                $deliveredStatus = $this->orderStatus->finalizePendingSuccess($lockedLeg->status);

                // ADR-111 decision 2 — the async counterpart to
                // attemptLeg()'s own capture, for a Digiflazz rc=03 leg
                // whose real price only ever arrives via webhook/poll.
                $realLegCostPriceSen = $this->booking->realCostSen(
                    is_array($supplierResponse) ? $supplierResponse : null,
                    $lockedLeg->supplier,
                );

                $lockedLeg->update([
                    'status' => $deliveredStatus->value,
                    'supplier_reference' => $supplierRef ?? $lockedLeg->supplier_reference,
                    'delivered_at' => now(),
                    'real_cost_price_sen' => $realLegCostPriceSen,
                ]);

                Log::info('Combo leg finalized as delivered');

                $this->attempts->closeLeg($lockedLeg->id, 'success', $supplierResponse);

                if (is_array($supplierResponse) && isset($supplierResponse['price'])) {
                    $drawdownPrice = (float) $supplierResponse['price'];
                }

                return $this->resolveComboOutcome($order->fresh());
            }

            // ADR-098 / ADR-102 decision 4 — same split-flag routing as
            // finalizePendingDelivery()'s own Failure branch.
            $requiresManualReview = $resendUnsafeWithSameReference && ! $outcomeConfirmedFailed;

            $failedStatus = $requiresManualReview
                ? $this->orderStatus->markNeedsReview($lockedLeg->status)
                : $this->orderStatus->finalizePendingFailure($lockedLeg->status);

            $lockedLeg->update(array_merge([
                'status' => $failedStatus->value,
                'failure_reason' => is_array($supplierResponse) ? ($supplierResponse['error_message'] ?? null) : null,
            ], $requiresManualReview ? [
                // ADR-103 decision 2 — same leg-level flag attemptLeg()
                // writes, populated here for the async (webhook/poll)
                // finalize path too, only when this leg actually lands
                // on NeedsReview (see attemptLeg()'s identical comment).
                'resend_unsafe_with_same_reference' => true,
            ] : []));

            $this->attempts->closeLeg($lockedLeg->id, 'failed', $supplierResponse);

            Log::warning($requiresManualReview ? 'Combo leg finalized as needs-review' : 'Combo leg finalized as failed', ['supplier_response' => $supplierResponse]);

            return $this->resolveComboOutcome($order->fresh());
        });

        if ($contradicted) {
            $this->lateResults->alert($lateResult);

            throw new InvalidOrderTransitionException("Combo leg #{$leg->id} is already final ({$leg->fresh()->status->value}); a contradicting supplier result was recorded");
        }

        if ($drawdownPrice !== null) {
            $this->supplierFunding->recordOrderDrawdown($order, $drawdownPrice, $leg->fresh());
        }

        return $resolved;
    }

    /**
     * ADR-032 decision 3 — the one money path out of Pending, reached
     * by a supplier webhook (primary) or the reconcile poll's own
     * check (backup, CheckSupplierDeliveryJob), never called directly
     * from fulfill() itself. $outcome must be Success or Failure — a
     * Pending order is by definition not yet finalized, so passing
     * Pending here is a caller bug, not a legitimate state.
     *
     * Idempotent by construction: OrderStatusService::finalizePendingSuccess()/
     * finalizePendingFailure() both require the order to currently be
     * Pending, so a second call (e.g. a duplicate webhook delivery)
     * observes the already-advanced state and throws
     * InvalidOrderTransitionException — same lock-then-guard pattern
     * fulfill() itself already uses for the identical PAY-2 reason.
     *
     * `$expectedSupplierId` (ADR-126 2026-10-23 addendum, decision 18): a
     * manual confirmation names the supplier it acted for; a different
     * supplier under the lock means the order was reassigned, and nothing
     * is written.
     */
    public function finalizePendingDelivery(Order $order, SupplierOutcome $outcome, ?string $supplierRef = null, mixed $supplierResponse = null, bool $resendUnsafeWithSameReference = false, bool $outcomeConfirmedFailed = false, ?int $expectedSupplierId = null): Order
    {
        if ($outcome === SupplierOutcome::Pending) {
            throw new OrderFulfillmentException(
                "finalizePendingDelivery() cannot be called with outcome=pending for order #{$order->id} — a Pending order is not yet finalized",
            );
        }

        $drawdownPrice = null;
        $contradicted = false;
        $lateResult = null;
        $requeueAt = null;

        $finalized = DB::transaction(function () use ($order, $outcome, $supplierRef, $supplierResponse, $resendUnsafeWithSameReference, $outcomeConfirmedFailed, $expectedSupplierId, &$drawdownPrice, &$contradicted, &$lateResult, &$requeueAt) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($expectedSupplierId !== null && $locked->supplier_id !== $expectedSupplierId) {
                throw ValidationException::withMessages(['order' => ['This order was moved to another supplier.']]);
            }

            Log::withContext(['reference_number' => $locked->reference_number]);

            // ADR-102 2026-10-05 addendum, decision 3: a supplier answer
            // that contradicts a terminal status is kept as evidence and
            // logged, never applied. Committed before the caller sees the
            // usual "already finalized" exception below.
            // ADR-127 decision 11: a Success on an order already
            // compensated is refused the same way, whoever reports it
            // (a webhook, the poll, Manual Queue, a supplier's `.done`):
            // the customer keeps the compensation, never both.
            if (LateSupplierResults::contradicts($locked->delivery_status, $outcome)
                || ($outcome === SupplierOutcome::Success && $locked->isAlreadyCompensated())) {
                $lateResult = $this->lateResults->record($locked, null, $outcome, $supplierResponse);
                $contradicted = true;

                return $locked;
            }

            if ($outcome === SupplierOutcome::Success) {
                $deliveredStatus = $this->orderStatus->finalizePendingSuccess($locked->delivery_status);

                // ADR-111 decision 2/3 — the async counterpart to
                // fulfill()'s own Success branch: a Digiflazz rc=03
                // order's real price only ever arrives here (webhook or
                // reconcile poll), never at the initial Pending response.
                $realCostPriceSen = $this->booking->realCostSen(
                    is_array($supplierResponse) ? $supplierResponse : null,
                    $locked->supplier,
                );

                $locked->update($this->booking->deliveredColumns(
                    $locked,
                    $deliveredStatus,
                    $supplierRef ?? $locked->supplier_ref,
                    $supplierResponse ?? $locked->supplier_response,
                    $realCostPriceSen,
                ));

                $this->booking->book($locked);
                $this->attempts->closeOrder($locked->id, 'success', $locked->supplier_response);

                Log::info('Pending delivery finalized as delivered', ['supplier_ref' => $supplierRef]);

                // ADR-083 decision 3 — the Digiflazz webhook (or the
                // reconcile poll's own checkStatus() re-submit) carries
                // the real `price` here; a `Pending` order's own initial
                // response never did, so this is the only place a
                // Digiflazz drawdown gets recorded.
                if (is_array($supplierResponse) && isset($supplierResponse['price'])) {
                    $drawdownPrice = (float) $supplierResponse['price'];
                }

                return $locked->fresh();
            }

            // ADR-098 / ADR-102 decision 4 — a Pending order's terminal
            // Failure can itself be a confirmed-Gagal or genuinely-
            // ambiguous case (this is exactly the path the real
            // PG-JLOMUJ1H23NE incident took: createOrder() returned
            // Pending, the reconcile poll's checkStatus() got a terminal
            // rc). Same split-flag routing as fulfill()'s own
            // synchronous Failure branch — a confirmed Gagal (Digiflazz)
            // routes to Failed even when the same reference is unsafe
            // to resubmit; only a genuinely unknown outcome (Gamevion's
            // duplicate_reference — which never reaches Pending in the
            // first place — or an unexpected exception) routes to
            // NeedsReview.
            $requiresManualReview = $resendUnsafeWithSameReference && ! $outcomeConfirmedFailed;

            $failedStatus = $requiresManualReview
                ? $this->orderStatus->markNeedsReview($locked->delivery_status)
                : $this->orderStatus->finalizePendingFailure($locked->delivery_status);

            $evidence = $supplierResponse ?? $locked->supplier_response;

            // ADR-147 decision 10: the async counterpart of fulfill()'s
            // confirmed-Gagal branch: failover or hold before Failed. The
            // pending attempt is closed first, so the failover row written
            // next is the one left pending. An admin's own package resend
            // that went Pending is never swapped.
            if (! $requiresManualReview) {
                $closed = $this->attempts->closeOrder($locked->id, 'failed', $evidence);
                $errorCode = is_array($evidence) && isset($evidence['error_code']) ? (string) $evidence['error_code'] : null;

                if ($closed?->attempt_type !== 'resend'
                    && ($requeueAt = $this->failover->requeue($locked, $errorCode, is_array($evidence) ? $evidence : null)) !== null) {
                    return $locked->fresh();
                }
            }

            $locked->update([
                'supplier_response' => $evidence,
                'delivery_status' => $failedStatus->value,
            ]);

            if ($requiresManualReview) {
                $this->attempts->closeOrder($locked->id, 'failed', $locked->supplier_response);
            }

            // Deliberately no voucher/retail-ledger action here — a
            // Pending order finalized as Failed (or NeedsReview) lands
            // on a state a synchronous rejection would too, so the
            // existing Failed-only voucher-issuance gate
            // (VoucherController::storeFromOrder()) applies unchanged —
            // and, for NeedsReview, is deliberately withheld until an
            // admin looks, same as every other NeedsReview case.
            // No cash was ever taken from OUR ledger for this order, so
            // there is nothing to reverse (ADR-004).
            //
            // ADR-083 decision 3 (grilled 2026-09-11): no supplier-ledger
            // action here either — a `Pending` response never carried a
            // `price` (see the Success branch above), so nothing was
            // ever recorded as drawn down for this order; a `Gagal`
            // after `Pending` writes no `REFUND`. If a real Digiflazz
            // account is later found to actually deduct saldo at
            // `Pending` submission and restore it on `Gagal`, this needs
            // a deliberate `REFUND`/`MANUAL_ADJUSTMENT` branch added
            // here — don't assume it.
            Log::warning($requiresManualReview ? 'Pending delivery finalized as needs-review' : 'Pending delivery finalized as failed', ['supplier_response' => $supplierResponse]);

            return $locked->fresh();
        });

        if ($contradicted) {
            $this->lateResults->alert($lateResult);

            throw new InvalidOrderTransitionException("Order #{$order->id} is already final ({$finalized->delivery_status->value}); a contradicting supplier result was recorded");
        }

        if ($drawdownPrice !== null) {
            $this->supplierFunding->recordOrderDrawdown($finalized, $drawdownPrice);
        }

        if ($requeueAt !== null) {
            $this->dispatchRequeued($finalized, $requeueAt);
        }

        return $finalized;
    }

    /** The webhooks' way in: a result for a reference this order or leg has since replaced. */
    public function recordSupersededResult(SupplierReference $sent, SupplierOutcome $outcome, mixed $supplierResponse): bool
    {
        return $this->lateResults->recordSuperseded($sent, $outcome, $supplierResponse);
    }

    /**
     * ADR-026 decision 4a — the one exit from `needs_review` that isn't
     * a retry: an admin manually cross-referenced Gamevion's own
     * dashboard (no automated lookup exists, see this class's own
     * doc comment) and confirmed the real invoice. Deliberately requires
     * that invoice number as input, not just a confirm click — it
     * closes the exact `supplier_ref` gap that caused the ambiguity in
     * the first place, giving this order the same audit trail a normal
     * delivery would have had. Same lock/transaction discipline as
     * fulfill() itself, and the same ledger-credit + voucher-commit
     * calls a normal successful delivery makes — this order genuinely
     * is delivered now, just confirmed by a human instead of a live API
     * response.
     *
     * ADR-106 decision 3 (2026-09-18) — the third gap this ADR found:
     * this method overwrites `Order.supplier_response`/`delivery_status`
     * exactly like fulfill() does, via a third code path with no
     * `order_resend_attempts` row of its own before now. Writes an
     * `attempt_type=manual_confirm` row so the durable log shows how a
     * needs_review order actually reached Delivered — outcome is always
     * 'success' (this method exists only to confirm a delivery, never a
     * failure), `note`/`triggered_by` come from this call's own params.
     */
    public function markDeliveredManually(Order $order, string $supplierRef, float $supplierPrice, ?string $note, string $confirmedBy): Order
    {
        $delivered = DB::transaction(function () use ($order, $supplierRef, $supplierPrice, $note, $confirmedBy) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            $deliveredStatus = $this->orderStatus->markDeliveredManually($locked->delivery_status);

            // ADR-127 decision 11: re-checked under the lock; the
            // controller's own check can go stale before it.
            if ($locked->isAlreadyCompensated()) {
                throw ValidationException::withMessages([
                    'delivery_status' => ['This order has already been compensated (voucher issued/restored or wallet refunded) — it cannot be marked delivered.'],
                ]);
            }

            Log::withContext(['reference_number' => $locked->reference_number]);

            // ADR-127 PR D: the price the admin read off the supplier's
            // dashboard with the invoice, in the supplier's currency. It
            // is the real cost (ADR-111) and the drawdown, as a webhook's
            // `price` would have been.
            $supplierResponse = [
                'manually_confirmed' => true,
                'confirmed_by' => $confirmedBy,
                'note' => $note,
                'price' => $supplierPrice,
                'confirmed_at' => now()->toISOString(),
            ];
            $realCostPriceSen = $locked->supplier === null
                ? null
                : $this->booking->realCostSen($supplierResponse, $locked->supplier);

            $locked->update($this->booking->deliveredColumns(
                $locked,
                $deliveredStatus,
                $supplierRef,
                $supplierResponse,
                $realCostPriceSen,
            ));

            $this->attempts->recordManualConfirmation($locked, $note, $confirmedBy);

            $this->booking->book($locked);

            Log::info('Delivery manually confirmed after needs_review', [
                'supplier_ref' => $supplierRef,
                'confirmed_by' => $confirmedBy,
            ]);

            return $locked->fresh();
        });

        // After commit, as every other drawdown (ADR-083 decision 3).
        $this->supplierFunding->recordOrderDrawdown($delivered, $supplierPrice);

        return $delivered;
    }

    /**
     * ADR-026 addendum (2026-09-16, found shipping ADR-098) — the
     * NeedsReview exit decision 4c's own rationale always assumed
     * existed but was never built: "An admin must resolve the order to
     * Delivered or a genuine Failed first" before Issue Voucher
     * becomes available. Structurally necessary for a
     * transactionAlreadyFormed order (ADR-098) — retry can never change
     * that outcome, so without this, that class of order has no exit
     * at all. Lands on plain Failed; Issue Voucher (VoucherController::
     * storeFromOrder(), unchanged) is a deliberately separate,
     * admin-triggered second step — this method credits nothing and
     * touches no ledger/voucher itself.
     *
     * Unlike markDeliveredManually()'s supplier_response OVERWRITE
     * (correct there — delivery succeeded, the prior ambiguous data no
     * longer matters), this MERGES: the original error_code/
     * error_message (the actual evidence this failed) stays, with the
     * admin's own confirmation appended alongside it, not replacing it.
     */
    public function confirmDeliveryFailed(Order $order, string $note, string $confirmedBy, array $evidence = []): Order
    {
        return DB::transaction(function () use ($order, $note, $confirmedBy, $evidence) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            // ADR-094 decision 31 — on a combo, the admin is confirming the
            // ambiguous legs failed: flip them, then roll up on the locked
            // legs. A Delivered leg makes it PartiallyDelivered, never a
            // whole-order Failed (which would over-compensate the goods
            // already received). A leg still Pending is still in flight.
            $failedStatus = $locked->deliveryLegs()->exists()
                ? $this->confirmComboLegsFailed($locked)
                : $this->orderStatus->markNeedsReviewAsFailed($locked->delivery_status);

            Log::withContext(['reference_number' => $locked->reference_number]);

            $locked->update([
                'supplier_response' => array_merge(
                    is_array($locked->supplier_response) ? $locked->supplier_response : [],
                    self::adminConfirmation($note, $confirmedBy) + $evidence,
                ),
                'delivery_status' => $failedStatus->value,
            ]);

            Log::warning('Delivery confirmed genuinely failed after needs_review', [
                'confirmed_by' => $confirmedBy,
                'resulting_status' => $failedStatus->value,
            ]);

            return $locked->fresh();
        });
    }

    /**
     * ADR-102 2026-10-05 addendum, decision 4: Confirm Failed asked the
     * supplier and its answer already settled the order (Delivered,
     * Failed or PartiallyDelivered). Keeps the admin's note beside that
     * answer; changes no status.
     */
    public function recordAdminConfirmation(Order $order, string $note, string $confirmedBy): Order
    {
        return DB::transaction(function () use ($order, $note, $confirmedBy) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            $locked->update(['supplier_response' => array_merge(
                is_array($locked->supplier_response) ? $locked->supplier_response : [],
                self::adminConfirmation($note, $confirmedBy),
            )]);

            return $locked->fresh();
        });
    }

    /** @return array{confirmed_failed_by: string, note: string, confirmed_at: string} */
    private static function adminConfirmation(string $note, string $confirmedBy): array
    {
        return ['confirmed_failed_by' => $confirmedBy, 'note' => $note, 'confirmed_at' => now()->toISOString()];
    }

    /** Caller holds the order lock. Returns the order's new status. */
    private function confirmComboLegsFailed(Order $locked): DeliveryStatus
    {
        $legs = OrderDeliveryLeg::query()->where('order_id', $locked->id)->lockForUpdate()->get();

        // ADR-103 decision 15: a leg with a live or unanswered attempt is
        // still in flight. A leg with no reference has never been sent.
        if ($legs->contains(fn (OrderDeliveryLeg $leg) => in_array($leg->status, [DeliveryStatus::Pending, DeliveryStatus::Processing], true))) {
            throw new OrderFulfillmentException(
                "Order #{$locked->id} still has a leg awaiting the supplier — refusing to confirm it failed",
            );
        }

        foreach ($legs as $leg) {
            if (in_array($leg->status, [DeliveryStatus::NeedsReview, DeliveryStatus::NotStarted], true)) {
                $leg->update(['status' => DeliveryStatus::Failed->value]);
            }
        }

        return match (DeliveryStatus::comboRollup($legs->pluck('status'))) {
            DeliveryStatus::PartiallyDelivered => $this->orderStatus->markPartiallyDelivered($locked->delivery_status),
            DeliveryStatus::Failed => $this->orderStatus->markNeedsReviewAsFailed($locked->delivery_status),
            default => throw new OrderFulfillmentException("Order #{$locked->id} has no failed leg to confirm"),
        };
    }

    /**
     * ADR-102 addendum (2026-09-29): recorded on the order (and so on the
     * ADR-106 attempt row) wherever an ambiguous outcome was auto-parked
     * at Pending instead of NeedsReview — the audit trail for decision 8.
     */
    public const AUTO_RECOVERY_NOTE = 'Ambiguous outcome — Pending, re-polled with the same reference (supplier replays a known ref).';

    /** Digiflazz: don't re-check a ref within 1 minute; the breaker cools down in 60s. */
    private const RECOVERY_POLL_DELAY_MINUTES = 2;

    private function resubmitReplaysOutcome(Order $order): bool
    {
        return SupplierAdapterFactory::resubmitReplaysOutcome($order->supplier);
    }

    /** Processing → Pending, keeping the stored reference; caller holds the row lock. */
    private function parkAmbiguousAsPending(Order $locked, array $supplierResponse): void
    {
        $locked->update([
            'delivery_status' => $this->orderStatus->markPending($locked->delivery_status)->value,
            'supplier_response' => $supplierResponse + ['auto_recovery' => self::AUTO_RECOVERY_NOTE],
        ]);
    }

    /** Public so the reconcile sweep's stale-Processing recovery reuses the same poll. */
    public function scheduleRecoveryPoll(Order $order): void
    {
        CheckSupplierDeliveryJob::dispatch($order)->delay(now()->addMinutes(self::RECOVERY_POLL_DELAY_MINUTES));
    }

    /**
     * ADR-125 decision 49: a manual supplier's Pending is the moment its
     * WhatsApp group is told. After commit (never post a rolled-back
     * attempt), and never allowed to fail the delivery; the notifier skips
     * a sandbox order and an API supplier.
     */
    private function postToManualSupplierAfterCommit(Order $order): void
    {
        if ($order->is_test || $order->supplier === null || $order->supplier->isApiBacked()) {
            return;
        }

        $orderId = $order->id;
        DB::afterCommit(function () use ($orderId) {
            try {
                app(SupplierGroupNotifier::class)->orderPosted($orderId);
            } catch (Throwable $e) {
                Log::warning('Supplier group post not queued', ['order_id' => $orderId, 'exception' => $e->getMessage()]);
            }
        });
    }
}
