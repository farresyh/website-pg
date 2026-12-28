<?php

namespace App\Services\Sandbox;

use App\Models\Order;
use App\Services\Supplier\SupplierAdapter;
use App\Services\Supplier\SupplierOrderRequest;
use App\Services\Supplier\SupplierResponse;
use App\Services\Supplier\SupplierStatusCheckRequest;
use App\Services\Supplier\ValidationNotSupportedException;

/**
 * ADR-160 decision 2: the simulated supplier of one test order. Makes no
 * network call. Its answers come only from the order and its stored
 * scenario, so a worker, a request and the sweep get the same one.
 */
final class SandboxSupplierAdapter implements SupplierAdapter
{
    /** Read by OrderFailoverService: a test order is held on this code, on no other. */
    public const CUTOFF_CODE = 'sandbox_cutoff';

    public function __construct(
        private readonly Order $order,
        private readonly SandboxScenario $scenario,
    ) {}

    public function checkBalance(): SupplierResponse
    {
        return SupplierResponse::success(['account_name' => 'Sandbox', 'account_email' => null, 'membership' => null, 'balance' => null]);
    }

    public function listProducts(): SupplierResponse
    {
        return SupplierResponse::success([]);
    }

    public function createOrder(SupplierOrderRequest $request): SupplierResponse
    {
        return match ($this->scenario) {
            SandboxScenario::Delivered => $this->delivered($request->referenceNumber),
            SandboxScenario::Failed, SandboxScenario::FailedRefunded => $this->failed(),
            SandboxScenario::PendingDelivered, SandboxScenario::PendingFailed, SandboxScenario::PendingFailedRefunded => SupplierResponse::pending(['message' => 'Sandbox: waiting for the supplier.']),
            // Unsafe to send again and not confirmed: the one answer that needs a person (ADR-102 decision 4).
            SandboxScenario::NeedsReview => SupplierResponse::failure(
                'duplicate_reference', 'Sandbox: the supplier did not say what happened.', resendUnsafeWithSameReference: true,
            ),
            SandboxScenario::ComboPartial => $this->legNumber($request->referenceNumber) === 1
                ? $this->delivered($request->referenceNumber)
                : $this->failed(),
            // Refused once; after the hold it goes through.
            SandboxScenario::Cutoff => $this->order->fulfil_not_before === null
                ? $this->failed(self::CUTOFF_CODE, 'Sandbox: the supplier is in its daily cutoff.')
                : $this->delivered($request->referenceNumber),
        };
    }

    public function checkStatus(SupplierStatusCheckRequest $request): SupplierResponse
    {
        return in_array($this->scenario, [SandboxScenario::PendingFailed, SandboxScenario::PendingFailedRefunded], true)
            ? $this->failed()
            : $this->delivered($request->supplierRef);
    }

    public function validatePlayer(string $playerId, ?string $serverId): SupplierResponse
    {
        throw new ValidationNotSupportedException('The sandbox supplier has no player validation.');
    }

    private function delivered(string $reference): SupplierResponse
    {
        // No price: a test order has no real cost, so profit keeps the catalog estimate.
        return SupplierResponse::success(['supplier_ref' => 'SANDBOX-'.$reference, 'message' => 'Sandbox: delivered.', 'price' => null]);
    }

    private function failed(string $code = 'sandbox_failed', string $message = 'Sandbox: the supplier refused the order.'): SupplierResponse
    {
        return SupplierResponse::failure($code, $message, outcomeConfirmedFailed: true);
    }

    /** ComboFulfillment::claimLeg() writes `{reference}-L{n}`, with a suffix on a retry. */
    private function legNumber(string $reference): int
    {
        return preg_match('/-L(\d+)(?:-|$)/', $reference, $m) === 1 ? (int) $m[1] : 1;
    }
}
