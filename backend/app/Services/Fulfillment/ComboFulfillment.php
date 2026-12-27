<?php

namespace App\Services\Fulfillment;

use App\Models\Order;
use App\Models\OrderDeliveryLeg;
use App\Models\SupplierReference;
use App\Services\Accounting\SupplierFundingService;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\InvalidOrderTransitionException;
use App\Services\Order\OrderStatusService;
use App\Services\Order\ReferenceNumberService;
use App\Services\Supplier\SupplierAdapterFactory;
use App\Services\Supplier\SupplierOrderRequest;
use App\Services\Supplier\SupplierOutcome;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Delivers a combo order: one supplier call for each leg, and the order's own
 * status rolled up from them (ADR-094, ADR-103). OrderFulfillmentService is
 * the only caller and stays the one entry point for every order; it sends a
 * combo here.
 *
 * Locks are always taken order first, then leg. No transaction spans two legs.
 */
final class ComboFulfillment
{
    public function __construct(
        private readonly OrderStatusService $orderStatus,
        private readonly ReferenceNumberService $referenceNumbers,
        private readonly SupplierAdapterFactory $supplierAdapters,
        private readonly SupplierFundingService $supplierFunding,
        private readonly DeliveryBooking $booking,
        private readonly DeliveryAttempts $attempts,
        private readonly LateSupplierResults $lateResults,
        private readonly RecoveryPoll $recoveryPoll,
    ) {}

    /**
     * ADR-094 decision 7: the combo counterpart to OrderFulfillmentService::fulfill()'s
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
     *     delivery_status (resolveOutcome()).
     */
    public function fulfill(Order $order, ?string $triggeredBy = null, ?string $note = null): Order
    {
        DB::transaction(function () use ($order) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            // ADR-102 decision 1 — see OrderFulfillmentService::fulfill()'s identical guard for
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
            if (! ResendSafety::sameReferenceWithinWindow($locked)) {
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
                $this->seedLegs($locked);
            }
        });

        $order = $order->fresh();

        $legs = OrderDeliveryLeg::query()->where('order_id', $order->id)->orderBy('leg_number')->get();
        $parkedForRecovery = false;

        foreach ($legs as $leg) {
            $parkedForRecovery = $this->attemptLeg($order, $leg, $triggeredBy, $note) || $parkedForRecovery;
        }

        $resolved = $this->resolveOutcome($order);

        // ADR-102 addendum (2026-09-29): a leg parked at Pending by the
        // replay-safe rule gets its first poll in ~2 minutes rather than
        // waiting for the 15-minute sweep.
        if ($parkedForRecovery) {
            $this->recoveryPoll->schedule($resolved);
        }

        return $resolved;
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
    public function recoverDeadPass(Order $order): Order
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

            return $this->resolveOutcome($locked);
        });

        if ($recovered->delivery_status === DeliveryStatus::Pending) {
            $this->recoveryPoll->schedule($recovered);
        }

        return $recovered;
    }

    /**
     * ADR-094 decision 7 (Phase 3b): the leg-level counterpart to
     * OrderFulfillmentService::finalizePendingDelivery() — reached by DigiflazzWebhookController
     * (primary, after parsing the -L{n} suffix) or
     * CheckSupplierDeliveryJob's combo branch (poll backup), never
     * called directly from fulfill() itself. $outcome must be
     * Success or Failure, same restriction OrderFulfillmentService::finalizePendingDelivery()
     * itself enforces.
     *
     * Idempotent by construction: OrderStatusService::finalizePendingSuccess()/
     * finalizePendingFailure() both require the LEG to currently be
     * Pending, so a duplicate webhook delivery for the same leg observes
     * the already-advanced state and throws InvalidOrderTransitionException
     * — same guard OrderFulfillmentService::finalizePendingDelivery() already relies on at the
     * order level, reused here unchanged since both operate on a plain
     * DeliveryStatus value.
     */
    public function finalizeLeg(OrderDeliveryLeg $leg, SupplierOutcome $outcome, ?string $supplierRef = null, mixed $supplierResponse = null, bool $resendUnsafeWithSameReference = false, bool $outcomeConfirmedFailed = false): Order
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
        // order-then-legs sequence confirmLegsFailed() uses.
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

                return $this->resolveOutcome($order->fresh());
            }

            // ADR-098 / ADR-102 decision 4 — same split-flag routing as
            // OrderFulfillmentService::finalizePendingDelivery()'s own Failure branch.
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

            return $this->resolveOutcome($order->fresh());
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

    /** Caller holds the order lock. Returns the order's new status. */
    public function confirmLegsFailed(Order $locked): DeliveryStatus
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
     * ADR-094 decision 1/4: one row per real leg — `package_components`
     * quantity > 1 (a repeated component) expands into that many leg
     * rows here, not a single row with a multiplier, so each one gets
     * its own `leg_number`/idempotency key/supplier_reference.
     */
    private function seedLegs(Order $order): void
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
                    // fulfill()'s first pass); feeds decision 4's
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
     * OrderFulfillmentService::fulfill() has. claimLeg() commits the reference, Processing and a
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
                $adapter = $this->supplierAdapters->forOrder($order, $component->supplier);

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
                    // routing OrderFulfillmentService::fulfill()'s own Failure branch uses.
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

                // ADR-111 decision 2 — the leg-scoped twin of OrderFulfillmentService::fulfill()'s
                // own capture; no order-level platform_profit recompute
                // here (that's resolveOutcome()'s job, once every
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
        if (SupplierAdapterFactory::canPollOutcome($lockedLeg->order, $lockedLeg->componentPackage?->supplier)) {
            $lockedLeg->update(['status' => DeliveryStatus::Pending->value]);

            $this->attempts->closeLeg($lockedLeg->id, 'pending', $attemptData + ['auto_recovery' => RecoveryPoll::NOTE]);

            return true;
        }

        $lockedLeg->update(['status' => DeliveryStatus::NeedsReview->value, 'failure_reason' => $reason] + $reviewColumns);

        $this->attempts->closeLeg($lockedLeg->id, 'failed', $attemptData);

        return false;
    }

    /**
     * ADR-103 decision 14: applies DeliveryStatus::comboRollup() to the
     * order and runs what each outcome owes. The rule itself lives there;
     * this is its side effects.
     *
     * Two guards first. A terminal order is left alone. An order at
     * Processing with a leg not yet final is left alone too: its pass still
     * owns it, so a webhook that lands mid-pass records its leg and nothing
     * more, and the pass's own end decides (a dead pass: recoverDeadPass()).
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
    private function resolveOutcome(Order $order): Order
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
}
