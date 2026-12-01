<?php

namespace App\Services\Fulfillment;

use App\Models\AdminUser;
use App\Models\LateSupplierResult;
use App\Models\Order;
use App\Models\OrderDeliveryLeg;
use App\Models\OrderResendAttempt;
use App\Services\Accounting\AccountingPeriod;
use App\Services\Accounting\SupplierFundingService;
use App\Services\Campaign\CampaignService;
use App\Services\Ledger\LedgerService;
use App\Services\NightMarket\NightMarketCardService;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\OrderStatusService;
use App\Services\Supplier\SupplierOutcome;
use App\Services\Voucher\VoucherService;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * ADR-102 2026-12-01 addenda (PRD §16 item 211): a delivered order, or a
 * delivered combo leg, whose supplier sent Gagal after Sukses on the
 * reference that delivered it goes back to Failed, so the ordinary remedies
 * apply (Resend or Retry with a new reference, Issue Voucher, the wallet
 * refund). One transaction under the order lock undoes what delivery did:
 * the order profit (reversed), the instruments (held again), the supplier
 * charge (a REFUND row), and the delivered timestamps. A super admin's call,
 * with a note; never automatic.
 */
final class LateFailureReopenService
{
    public const ATTEMPT_TYPE = 'late_failure_reopen';

    public function __construct(
        private readonly OrderStatusService $orderStatus,
        private readonly LedgerService $ledger,
        private readonly SupplierFundingService $supplierFunding,
        private readonly VoucherService $vouchers,
        private readonly CampaignService $campaigns,
        private readonly NightMarketCardService $nightMarketCards,
    ) {}

    /** The late failure that lets this single order be reopened, or null. Read model; reopen() re-checks under the lock. */
    public static function evidence(Order $order): ?LateSupplierResult
    {
        return self::failureOn($order->id, null, (string) $order->reference_number);
    }

    /** The same for one combo leg, on the leg's own reference. */
    public static function legEvidence(OrderDeliveryLeg $leg): ?LateSupplierResult
    {
        return self::failureOn($leg->order_id, $leg->id, (string) $leg->reference_number);
    }

    /**
     * The legs of a combo order an admin may reopen now (the Order Detail flag).
     *
     * @return list<int>
     */
    public static function reopenableLegIds(Order $order): array
    {
        if (! self::comboOrderReopenable($order)) {
            return [];
        }

        return $order->deliveryLegs()->where('status', DeliveryStatus::Delivered->value)->get()
            ->filter(fn (OrderDeliveryLeg $leg) => self::legEvidence($leg) !== null)
            ->pluck('id')->values()->all();
    }

    /**
     * ADR-102 2026-12-01 combo addendum, decision C6: reopened orders not yet
     * delivered again or compensated, whose revenue sits in a month up to
     * `$toExclusive`. The month close waits for them, so a closed month never moves.
     *
     * @return Collection<int, string> order numbers
     */
    public static function unresolvedRecognisedBefore(CarbonInterface $toExclusive): Collection
    {
        return Order::query()
            ->whereHas('resendAttempts', fn ($q) => $q->where('attempt_type', self::ATTEMPT_TYPE))
            ->where('delivery_status', '!=', DeliveryStatus::Delivered->value)
            ->whereNotNull('recognised_at')
            ->where('recognised_at', '<', $toExclusive)
            ->get()
            ->reject(fn (Order $order) => $order->isAlreadyCompensated())
            ->pluck('order_number')
            ->values();
    }

    public function reopen(Order $order, string $note, AdminUser $admin): Order
    {
        return DB::transaction(function () use ($order, $note, $admin) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($locked->isCombo() || $locked->deliveryLegs()->exists()) {
                throw ValidationException::withMessages(['order' => ['A combo order is reopened one leg at a time.']]);
            }

            if ($locked->delivery_status !== DeliveryStatus::Delivered) {
                throw ValidationException::withMessages(['order' => ['Only a delivered order can be reopened.']]);
            }
            $failed = $this->orderStatus->reopenAfterLateFailure($locked->delivery_status);

            $evidence = self::evidence($locked);
            if ($evidence === null) {
                throw ValidationException::withMessages(['order' => ['Only a supplier failure reported late on the reference that delivered this order can reopen it.']]);
            }

            $this->undoDelivery($locked, null, $evidence, $admin);

            // The refunded charge is no longer this order's cost; the next delivery writes both again.
            $locked->update([
                'delivery_status' => $failed->value,
                'delivered_at' => null,
                'real_cost_price_sen' => null,
            ]);

            $this->audit($locked, null, $evidence, $note, $admin);

            return $locked->fresh();
        });
    }

    /**
     * ADR-102 2026-12-01 combo addendum (C1–C5): one delivered leg back to
     * Failed; the order rolls up to PartiallyDelivered (another leg still
     * delivered) or Failed. Retry then resends the leg with a new reference,
     * or settlement compensates its share.
     */
    public function reopenLeg(Order $order, int $legId, string $note, AdminUser $admin): Order
    {
        return DB::transaction(function () use ($order, $legId, $note, $admin) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            $legs = OrderDeliveryLeg::query()->where('order_id', $locked->id)->orderBy('leg_number')->lockForUpdate()->get();
            $leg = $legs->firstWhere('id', $legId);

            if ($leg === null) {
                throw ValidationException::withMessages(['leg_id' => ['This leg does not belong to this order.']]);
            }
            if (! self::comboOrderReopenable($locked)) {
                throw ValidationException::withMessages(['order' => ['Only a delivered combo, or a partially delivered one not yet compensated, can have a leg reopened.']]);
            }
            if ($leg->status !== DeliveryStatus::Delivered) {
                throw ValidationException::withMessages(['leg_id' => ['Only a delivered leg can be reopened.']]);
            }

            $evidence = self::legEvidence($leg);
            if ($evidence === null) {
                throw ValidationException::withMessages(['leg_id' => ['Only a supplier failure reported late on the reference that delivered this leg can reopen it.']]);
            }

            $this->undoDelivery($locked, $leg, $evidence, $admin);

            $leg->update([
                'status' => $this->orderStatus->reopenAfterLateFailure($leg->status)->value,
                'delivered_at' => null,
                'real_cost_price_sen' => null,
                'failure_reason' => 'The supplier reported failure after confirming delivery.',
            ]);

            $rollup = DeliveryStatus::comboRollup($legs->map(fn (OrderDeliveryLeg $l) => $l->status));
            $locked->update([
                'delivery_status' => $this->orderStatus->reopenComboAfterLateLegFailure($locked->delivery_status, $rollup)->value,
                'delivered_at' => null,
            ]);

            $this->audit($locked, $leg, $evidence, $note, $admin);

            return $locked->fresh();
        });
    }

    private static function failureOn(int $orderId, ?int $legId, string $reference): ?LateSupplierResult
    {
        $late = LateSupplierResult::query()
            ->where('order_id', $orderId)
            ->where('order_delivery_leg_id', $legId)
            ->where('supplier_reference', $reference)
            ->get();

        if ($late->contains(fn (LateSupplierResult $r) => $r->outcome === SupplierOutcome::Success)) {
            return null;
        }

        return $late->first(fn (LateSupplierResult $r) => $r->outcome === SupplierOutcome::Failure);
    }

    /** C1: delivered, or partially delivered and not yet settled (a settled one needs more compensation, another design). */
    private static function comboOrderReopenable(Order $order): bool
    {
        return $order->delivery_status === DeliveryStatus::Delivered
            || ($order->delivery_status === DeliveryStatus::PartiallyDelivered && ! $order->isAlreadyCompensated());
    }

    /** Caller holds the order lock (and the leg's). */
    private function undoDelivery(Order $locked, ?OrderDeliveryLeg $leg, LateSupplierResult $evidence, AdminUser $admin): void
    {
        // A closed month's figures never move (ADR-127 decision 3): reopen the month first.
        if ($locked->recognised_at !== null) {
            AccountingPeriod::assertOpen($locked->recognised_at, 'order');
        }

        $reference = (string) ($leg?->reference_number ?? $locked->reference_number);

        // An unsettled partial combo has credited nothing yet; the reversal is then a no-op.
        $this->ledger->reverseOrderProfit($locked);
        $this->vouchers->reopen($locked->id);
        $this->campaigns->reopen($locked->id);
        $this->nightMarketCards->reopen($locked->id);
        $this->supplierFunding->recordOrderRefund(
            $locked,
            $reference,
            $admin->id,
            "Supplier failed {$reference} after confirming it (late result #{$evidence->id}); order {$locked->order_number} reopened",
            $leg,
        );
    }

    private function audit(Order $locked, ?OrderDeliveryLeg $leg, LateSupplierResult $evidence, string $note, AdminUser $admin): void
    {
        OrderResendAttempt::query()->create([
            'order_id' => $locked->id,
            'order_delivery_leg_id' => $leg?->id,
            'attempt_type' => self::ATTEMPT_TYPE,
            'package_id' => $leg?->component_package_id ?? $locked->package_id,
            'cost_price_sen' => $leg === null ? $locked->cost_price : (int) ($leg->componentPackage?->cost_price ?? 0),
            'standard_selling_price_sen' => $leg?->selling_price_sen ?? $locked->standard_selling_price,
            'outcome' => 'failed',
            'supplier_response' => $evidence->payload,
            'note' => $note,
            'triggered_by' => $admin->name,
        ]);

        Log::warning('Delivered order reopened after a late supplier failure', [
            'order_id' => $locked->id,
            'order_delivery_leg_id' => $leg?->id,
            'late_supplier_result_id' => $evidence->id,
            'admin_id' => $admin->id,
        ]);
    }
}
