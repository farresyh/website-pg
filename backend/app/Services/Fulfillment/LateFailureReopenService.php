<?php

namespace App\Services\Fulfillment;

use App\Models\LateSupplierResult;
use App\Models\Order;
use App\Models\OrderResendAttempt;
use App\Models\AdminUser;
use App\Services\Accounting\AccountingPeriod;
use App\Services\Accounting\SupplierFundingService;
use App\Services\Campaign\CampaignService;
use App\Services\Ledger\LedgerService;
use App\Services\NightMarket\NightMarketCardService;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\OrderStatusService;
use App\Services\Supplier\SupplierOutcome;
use App\Services\Voucher\VoucherService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * ADR-102 2026-12-01 addendum (PRD §16 item 211): a delivered order whose
 * supplier sent Gagal after Sukses, on the reference that delivered it, goes
 * back to Failed so the ordinary remedies (Resend with a new reference, Issue
 * Voucher, the wallet refund) apply. One transaction under the order lock
 * undoes what delivery did: the order profit (reversed), the instruments
 * (held again), the supplier charge (a REFUND row), and the delivered
 * timestamps. A super admin's call, with a note; never automatic.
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

    /** The late failure that lets this order be reopened, or null. Read model for the admin; reopen() re-checks under the lock. */
    public static function evidence(Order $order): ?LateSupplierResult
    {
        $reference = (string) $order->reference_number;
        $late = LateSupplierResult::query()
            ->where('order_id', $order->id)
            ->whereNull('order_delivery_leg_id')
            ->where('supplier_reference', $reference)
            ->get();

        if ($late->contains(fn (LateSupplierResult $r) => $r->outcome === SupplierOutcome::Success)) {
            return null;
        }

        return $late->first(fn (LateSupplierResult $r) => $r->outcome === SupplierOutcome::Failure);
    }

    public function reopen(Order $order, string $note, AdminUser $admin): Order
    {
        return DB::transaction(function () use ($order, $note, $admin) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            // Combo legs reopen per leg (a separate change); a leg's late result never qualifies here.
            if ($locked->isCombo() || $locked->deliveryLegs()->exists()) {
                throw ValidationException::withMessages(['order' => ['A combo order cannot be reopened here yet.']]);
            }

            if ($locked->delivery_status !== DeliveryStatus::Delivered) {
                throw ValidationException::withMessages(['order' => ['Only a delivered order can be reopened.']]);
            }
            $failed = $this->orderStatus->reopenAfterLateFailure($locked->delivery_status);

            $evidence = self::evidence($locked);
            if ($evidence === null) {
                throw ValidationException::withMessages(['order' => ['Only a supplier failure reported late on the reference that delivered this order can reopen it.']]);
            }

            // A closed month's figures never move (ADR-127 decision 3): reopen the month first.
            if ($locked->recognised_at !== null) {
                AccountingPeriod::assertOpen($locked->recognised_at, 'order');
            }

            $reference = (string) $locked->reference_number;

            $this->ledger->reverseOrderProfit($locked);
            $this->vouchers->reopen($locked->id);
            $this->campaigns->reopen($locked->id);
            $this->nightMarketCards->reopen($locked->id);
            $this->supplierFunding->recordOrderRefund(
                $locked,
                $reference,
                $admin->id,
                "Supplier failed {$reference} after confirming it (late result #{$evidence->id}); order {$locked->order_number} reopened",
            );

            // The refunded charge is no longer this order's cost; the next delivery writes both again.
            $locked->update([
                'delivery_status' => $failed->value,
                'delivered_at' => null,
                'real_cost_price_sen' => null,
            ]);

            OrderResendAttempt::query()->create([
                'order_id' => $locked->id,
                'attempt_type' => self::ATTEMPT_TYPE,
                'package_id' => $locked->package_id,
                'cost_price_sen' => $locked->cost_price,
                'standard_selling_price_sen' => $locked->standard_selling_price,
                'outcome' => 'failed',
                'supplier_response' => $evidence->payload,
                'note' => $note,
                'triggered_by' => $admin->name,
            ]);

            Log::warning('Delivered order reopened after a late supplier failure', [
                'order_id' => $locked->id,
                'reference_number' => $reference,
                'late_supplier_result_id' => $evidence->id,
                'admin_id' => $admin->id,
            ]);

            return $locked->fresh();
        });
    }
}
