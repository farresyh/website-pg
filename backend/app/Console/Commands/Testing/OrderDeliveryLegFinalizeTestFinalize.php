<?php

namespace App\Console\Commands\Testing;

use App\Models\OrderDeliveryLeg;
use App\Services\Fulfillment\OrderFulfillmentService;
use App\Services\Order\InvalidOrderTransitionException;
use App\Services\Supplier\SupplierOutcome;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * ADR-103 decision 2/consequence-to-track: the leg-level counterpart to
 * OrderFinalizePendingDeliveryTestFinalize — invoked as a genuinely
 * separate OS process so two finalizePendingDeliveryLeg() calls for the
 * same OrderDeliveryLeg (a duplicate webhook delivery for one combo leg)
 * race for real, proving the leg's own lockForUpdate() serializes the
 * NEW `resend_unsafe_with_same_reference` write exactly like it already
 * serializes the leg's `status` write.
 *
 * `success` (ADR-102 2026-10-05 addendum, decision 7): two different legs
 * of one order finalized at once, proving leg + roll-up commit together.
 */
#[Signature('app:order-delivery-leg-finalize-test-finalize {legId} {resultFile} {outcome=needs_review}')]
#[Description('Test-only: attempt to finalize a single combo OrderDeliveryLeg (needs_review or success) and write the outcome to a result file.')]
class OrderDeliveryLegFinalizeTestFinalize extends Command
{
    public function handle(): int
    {
        $leg = OrderDeliveryLeg::query()->findOrFail((int) $this->argument('legId'));
        $resultFile = $this->argument('resultFile');

        $service = app(OrderFulfillmentService::class);

        try {
            $this->argument('outcome') === 'success'
                ? $service->finalizePendingDeliveryLeg($leg, SupplierOutcome::Success, 'SN-RACE-'.$leg->leg_number)
                : $service->finalizePendingDeliveryLeg(
                    $leg,
                    SupplierOutcome::Failure,
                    null,
                    ['error_message' => 'duplicate_reference'],
                    resendUnsafeWithSameReference: true,
                    outcomeConfirmedFailed: false,
                );
            file_put_contents($resultFile, 'success');
        } catch (InvalidOrderTransitionException $e) {
            file_put_contents($resultFile, 'failed:'.$e->getMessage());
        }

        return self::SUCCESS;
    }
}
