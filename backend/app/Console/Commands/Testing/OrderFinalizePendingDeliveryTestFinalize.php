<?php

namespace App\Console\Commands\Testing;

use App\Models\Order;
use App\Services\Fulfillment\OrderFulfillmentService;
use App\Services\Order\InvalidOrderTransitionException;
use App\Services\Supplier\SupplierOutcome;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Test-only helper, same pattern as OrderFulfillmentTestFulfill: invoked
 * as a genuinely separate OS process so two finalizePendingDelivery()
 * calls for the same Order (a duplicate webhook delivery, or a webhook
 * racing the reconcile poll) race for real (ADR-032 decision 3).
 * finalizePendingDelivery() never calls the supplier adapter, so no
 * fake binding is needed here — the thing being proven is the Order
 * row lock, not supplier connectivity.
 *
 * ADR-147: `gagalRc` finalizes as a confirmed Gagal with that rc instead
 * of a success, so a failover can race a second webhook for the same ref.
 */
#[Signature('app:order-finalize-pending-delivery-test-finalize {orderId} {resultFile} {gagalRc?}')]
#[Description('Test-only: attempt to finalize a single Pending order and write the outcome to a result file.')]
class OrderFinalizePendingDeliveryTestFinalize extends Command
{
    public function handle(): int
    {
        $order = Order::query()->findOrFail((int) $this->argument('orderId'));
        $resultFile = $this->argument('resultFile');

        $service = app(OrderFulfillmentService::class);

        try {
            $rc = $this->argument('gagalRc');
            $rc === null
                ? $service->finalizePendingDelivery($order, SupplierOutcome::Success, 'DGFLZ-CONCURRENCY-TEST')
                : $service->finalizePendingDelivery($order, SupplierOutcome::Failure, null, ['rc' => $rc, 'error_code' => $rc, 'error_message' => "Gagal rc {$rc}"], outcomeConfirmedFailed: true);
            file_put_contents($resultFile, 'success');
        } catch (InvalidOrderTransitionException $e) {
            file_put_contents($resultFile, 'failed:'.$e->getMessage());
        }

        return self::SUCCESS;
    }
}
