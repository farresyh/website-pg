<?php

namespace App\Services\Fulfillment;

use App\Models\LateSupplierResult;
use App\Models\Order;
use App\Models\OrderDeliveryLeg;
use App\Models\SupplierReference;
use App\Services\Backup\BackupFailureAlerter;
use App\Services\Order\DeliveryStatus;
use App\Services\Supplier\SupplierOutcome;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A supplier answer that arrives too late to act on (ADR-102 2026-10-05,
 * 2026-11-15 and 2026-11-24 addenda): it contradicts a final status, or it is
 * for a reference the order has since replaced. It is kept as evidence and an
 * admin is told; the order and its money are never changed here.
 */
final class LateSupplierResults
{
    public function __construct(
        private readonly BackupFailureAlerter $alerter,
    ) {}

    /** ADR-102 2026-10-05 addendum, decision 3 — Sukses after a Gagal-backed status, or Gagal after Delivered. */
    public static function contradicts(DeliveryStatus $status, SupplierOutcome $outcome): bool
    {
        return $outcome === SupplierOutcome::Success
            ? in_array($status, [DeliveryStatus::Failed, DeliveryStatus::PartiallyDelivered], true)
            : $status === DeliveryStatus::Delivered;
    }

    /**
     * ADR-102 2026-11-24 addendum, decisions 4 and 7 (Q1, Q2, Q7): a supplier
     * result for a reference this order or leg has since replaced. It never
     * changes the order or leg. A Success may mean the player has the item:
     * it is kept as a late result (alert, Order Detail banner, refunds held)
     * whatever the current status. A Failure or Pending agrees with the
     * reference having been replaced, so nothing is kept.
     *
     * Decided under the order lock, then the leg's (F4), so it serializes
     * with fulfill(), finalize and a failover. False when the reference is
     * the current one after all: the caller retries the normal path.
     */
    public function recordSuperseded(SupplierReference $sent, SupplierOutcome $outcome, mixed $supplierResponse): bool
    {
        $lateResult = null;

        $superseded = DB::transaction(function () use ($sent, $outcome, $supplierResponse, &$lateResult) {
            $order = Order::query()->lockForUpdate()->findOrFail($sent->order_id);
            $leg = $sent->order_delivery_leg_id === null
                ? null
                : OrderDeliveryLeg::query()->lockForUpdate()->findOrFail($sent->order_delivery_leg_id);

            if (($leg?->reference_number ?? $order->reference_number) === $sent->reference) {
                return false;
            }

            if ($outcome === SupplierOutcome::Success) {
                $lateResult = $this->record($order, $leg, $outcome, $supplierResponse, $sent->reference);
            } else {
                Log::info('Supplier result on a superseded reference agrees with it; nothing kept', ['outcome' => $outcome->value]);
            }

            return true;
        });

        $this->alert($lateResult);

        return $superseded;
    }

    /**
     * ADR-102 2026-11-15 addendum: the one writer of a contradicting supplier
     * result, for an order or a combo leg, under the caller's lock. Returns
     * the new row, or null when the same result (same reference and outcome)
     * was already recorded: a redelivered webhook or a repeated poll alerts once.
     */
    public function record(Order $order, ?OrderDeliveryLeg $leg, SupplierOutcome $outcome, mixed $supplierResponse, ?string $reference = null): ?LateSupplierResult
    {
        // A superseded reference (ADR-102 2026-11-24 addendum) is passed in; otherwise the current one.
        $reference ??= (string) ($leg?->reference_number ?? $order->reference_number);

        Log::error('Supplier result contradicts the final status — kept as evidence, status unchanged', [
            'order_id' => $order->id,
            'order_delivery_leg_id' => $leg?->id,
            'status' => ($leg?->status ?? $order->delivery_status)->value,
            'outcome' => $outcome->value,
        ]);

        $inserted = LateSupplierResult::query()->insertOrIgnore([
            'order_id' => $order->id,
            'order_delivery_leg_id' => $leg?->id,
            'outcome' => $outcome->value,
            'supplier_reference' => $reference,
            'payload' => json_encode(is_array($supplierResponse) ? $supplierResponse : ['outcome' => $outcome->value]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $inserted === 0 ? null : LateSupplierResult::query()
            ->where('supplier_reference', $reference)->where('outcome', $outcome->value)->first();
    }

    /**
     * ADR-139 decision 29 and the ADR-102 2026-11-15 addendum: a Success after
     * Failed (or after compensation) may mean the player has the item and a
     * refund too; a Failure after Delivered may mean the player has nothing.
     * Either way the supplier balance moved without a ledger row, so the
     * admin records the adjustment. Best effort: an alert failure never
     * changes the outcome.
     */
    public function alert(?LateSupplierResult $result): void
    {
        if ($result === null) {
            return;
        }

        try {
            $order = $result->order;
            $leg = $result->leg;
            $price = $result->payload['price'] ?? null;
            $priceText = is_numeric($price) ? number_format((float) $price).' '.($leg?->supplier ?? $order->supplier)?->currency : 'an unreported amount';
            $where = "Order {$order->order_number}".($leg !== null ? " (combo leg {$leg->leg_number})" : '');

            $status = $leg?->status ?? $order->delivery_status;
            $current = $leg?->reference_number ?? $order->reference_number;
            $which = $result->supplier_reference === $current ? 'reference' : 'an earlier reference';
            $adjustment = "The supplier ledger has no row for this charge: once confirmed, record a manual adjustment of -{$priceText}.";

            // ADR-102 2026-11-24 addendum, decision 10 (F3): a Success is worded by
            // where the order stands now; Delivered and in flight only happen on a
            // superseded reference.
            [$context, $message] = match (true) {
                $result->outcome !== SupplierOutcome::Success => ['Supplier reported failure after the order was delivered',
                    "{$where} is delivered, but the supplier later reported failure for reference {$result->supplier_reference}. "
                    .'The customer may not have the credit: check with the supplier and the customer. '
                    // ADR-102 2026-12-01 addendum: Reopen records the supplier's refund itself; a manual adjustment as well would count it twice.
                    .'If it was not delivered, a super admin reopens the order from Order Detail (Reopen), which records the supplier refund of '
                    ."{$priceText} and reverses the profit; then resend or issue a voucher. Do not also record a manual adjustment."],
                $status === DeliveryStatus::Delivered => ['Supplier reported success on an earlier reference of a delivered order',
                    "{$where} was delivered under reference {$current}, but the supplier also reported success for {$which} {$result->supplier_reference}, charging {$priceText}. "
                    .'The credit may have been delivered twice: check with the supplier. '.$adjustment],
                in_array($status, [DeliveryStatus::NotStarted, DeliveryStatus::Processing, DeliveryStatus::Pending, DeliveryStatus::NeedsReview], true) => ['Supplier reported success while the order is being sent again',
                    "{$where} is {$status->value} on a newer attempt, but the supplier reported success for {$which} {$result->supplier_reference}, charging {$priceText}. "
                    .'No further automatic attempt will be sent; the one in flight may still deliver, so the credit may arrive twice. '
                    .'Check with the supplier and the customer before any refund, resend or settlement. '.$adjustment],
                default => ['Supplier reported success after the order failed',
                    "{$where} is {$status->value}".($order->isAlreadyCompensated() ? ' and already compensated' : '')
                    .", but the supplier later reported success for {$which} {$result->supplier_reference}, charging {$priceText}. "
                    .'The credit may have been delivered: check with the supplier and the customer before any refund, resend or settlement. '.$adjustment],
            };

            $this->alerter->alert($context, $message, 'Late supplier result');
        } catch (Throwable $e) {
            Log::error('Late supplier result alert failed', ['late_supplier_result_id' => $result->id, 'exception' => $e->getMessage()]);
        }
    }
}
