<?php

namespace App\Services\Fulfillment;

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
        private readonly RecoveryPoll $recoveryPoll,
        private readonly ComboFulfillment $combos,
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
        // gate — not threaded through ComboFulfillment.
        if ($order->isCombo()) {
            return $this->combos->fulfill($order, $triggeredBy, $note);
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
            // delivery. Combo orders never reach this line (ComboFulfillment::fulfill()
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
            if ($resubmit && ! ResendSafety::sameReferenceWithinWindow($locked)) {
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

                $adapter = $this->supplierAdapters->forOrder($locked, $locked->supplier);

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

    /** The webhooks' and the poll's way in: the final answer for one leg of a combo. */
    public function finalizePendingDeliveryLeg(OrderDeliveryLeg $leg, SupplierOutcome $outcome, ?string $supplierRef = null, mixed $supplierResponse = null, bool $resendUnsafeWithSameReference = false, bool $outcomeConfirmedFailed = false): Order
    {
        return $this->combos->finalizeLeg($leg, $outcome, $supplierRef, $supplierResponse, $resendUnsafeWithSameReference, $outcomeConfirmedFailed);
    }

    /** The reconcile sweep's way in: a combo whose worker died mid-pass. */
    public function recoverDeadComboPass(Order $order): Order
    {
        return $this->combos->recoverDeadPass($order);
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
                ? $this->combos->confirmLegsFailed($locked)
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

    public const AUTO_RECOVERY_NOTE = RecoveryPoll::NOTE;

    private function resubmitReplaysOutcome(Order $order): bool
    {
        return SupplierAdapterFactory::canPollOutcome($order, $order->supplier);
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
        $this->recoveryPoll->schedule($order);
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
