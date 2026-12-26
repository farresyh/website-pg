<?php

namespace App\Services\Fulfillment;

use App\Models\Order;
use App\Models\OrderDeliveryLeg;
use App\Models\Package;
use App\Models\Supplier;
use App\Services\Order\DeliveryStatus;
use App\Services\Supplier\Digiflazz\DigiflazzAdapter;
use App\Services\Supplier\SupplierAdapterFactory;

/**
 * Whether an order can be sent to its supplier again without buying twice or
 * asking for nothing (ADR-102). Reads the order only; the admin screen, the
 * resend, the poll and fulfill() all ask here.
 */
final class ResendSafety
{
    /**
     * ADR-102 2026-11-05 addendum: whether this order's stored reference may
     * still be re-submitted. Past the supplier's `max_reconcile_age_days` the
     * supplier no longer recognises it, so a re-submit would be a new
     * purchase. The poll, Check supplier, Confirm Failed and every re-submit
     * (plain and combo leg) read this one rule. A manual supplier has no window.
     */
    public static function sameReferenceWithinWindow(Order $order): bool
    {
        $maxAgeDays = ($order->fulfilmentSupplier()?->pendingPolicy() ?? Supplier::defaultPendingPolicy())['max_age_days'];

        return $maxAgeDays === null || $order->created_at->gt(now()->subDays($maxAgeDays));
    }

    /**
     * ADR-026 addendum (2026-09-16, found shipping ADR-098), renamed by
     * ADR-102 decision 3/5 — the raw "resubmitting this reference is
     * unsafe" signal (never routing — see SupplierResponse's own
     * doc comment for the split from outcomeConfirmedFailed). Drives
     * the admin panel's "Resending is unlikely to change this outcome"
     * warning text. Reconstructs the same classification
     * `ReconcilePendingDeliveriesCommand`'s catch-up queries use, from
     * the persisted `error_code` alone (the original `SupplierResponse`
     * itself is long gone by the time an admin is looking at this
     * order) — never a second hand-copied rc list,
     * `DigiflazzAdapter::resendUnsafeWithSameReference()` stays the
     * single source of truth.
     */
    public static function unsafeWithSameReference(Order $order): bool
    {
        $errorCode = $order->supplier_response['error_code'] ?? null;

        if ($errorCode === null) {
            return false;
        }

        if ($errorCode === 'duplicate_reference') {
            return true;
        }

        return $order->supplier?->slug === 'digiflazz'
            && DigiflazzAdapter::resendUnsafeWithSameReference((string) $errorCode);
    }

    /**
     * ADR-102 decision 3 — the SCOPED rule that actually disables the
     * Resend/Retry button (as opposed to unsafeWithSameReference()
     * above, the raw underlying signal): a non-combo order only
     * disables from NeedsReview, since a non-combo Failed order always
     * gets a fresh reference on resend (decision 9) and is therefore
     * NEVER genuinely futile there — consulting the flag for a Failed
     * non-combo order would wrongly disable a perfectly resendable
     * order (e.g. one that just correctly landed on Failed via decision
     * 4's reclassification) forever.
     *
     * ADR-103 decision 8 — a combo order's own "combo" branch (this
     * method used to short-circuit true for ANY combo order whose own
     * `supplier_response` looked unsafe, which in practice was always
     * false — a real combo order never populates that column, only its
     * legs do) is retired and folded into the same NeedsReview-only
     * rule via an OR-rollup: unsafe if ANY leg is currently NeedsReview
     * with its own `resend_unsafe_with_same_reference` flag set. One
     * Retry click retries every outstanding leg together (decision 7 —
     * no per-leg admin UI), so one genuinely unsafe leg is enough to
     * warrant the same disable+override-reason treatment. A Failed leg
     * is never checked here, same reasoning as the non-combo case above
     * — decision 3 always mints it a fresh reference on retry.
     */
    public static function needsOverride(Order $order): bool
    {
        if ($order->deliveryLegs->isNotEmpty()) {
            return $order->deliveryLegs
                ->where('status', DeliveryStatus::NeedsReview)
                ->contains(fn (OrderDeliveryLeg $leg) => $leg->resend_unsafe_with_same_reference === true);
        }

        if (! self::unsafeWithSameReference($order)) {
            return false;
        }

        return $order->delivery_status === DeliveryStatus::NeedsReview;
    }

    public const PAST_WINDOW_MESSAGE = 'This order is too old to re-submit with the same reference: the supplier no longer recognises it, so it would be a new purchase. Use Confirm Failed.';

    public const PACKAGE_SWAP_BLOCKED_MESSAGE = 'This order is still awaiting the supplier\'s final answer for its original package. Retry the same package, or settle it first (Check Supplier / Confirm Failed), then resend a different package from Failed.';

    /**
     * ADR-102 2026-10-05 addendum, decision 8: a NeedsReview resend reuses
     * the ref_id (ORD-8), and a replay-safe supplier answers a known ref_id
     * with the original transaction — so a different package would record
     * one package's profit while the supplier replays another's. A swap
     * from Failed takes a fresh reference and stays allowed.
     */
    public static function blocksPackageSwapTo(Order $order, Package $target): bool
    {
        return $order->delivery_status === DeliveryStatus::NeedsReview
            && $target->id !== $order->package_id
            && SupplierAdapterFactory::resubmitReplaysOutcome($order->supplier);
    }
}
