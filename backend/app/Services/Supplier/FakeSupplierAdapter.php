<?php

namespace App\Services\Supplier;

use Illuminate\Support\Str;

/**
 * ADR-023 decision #6: the supplier of the `e2e` environment, so the browser
 * tests run the whole checkout without a network call. Always delivers. A
 * test order has its own simulated supplier (SandboxSupplierAdapter).
 */
final class FakeSupplierAdapter implements SupplierAdapter
{
    public function checkBalance(): SupplierResponse
    {
        return SupplierResponse::success([
            'account_name' => 'E2E',
            'account_email' => null,
            'membership' => null,
            'balance' => null,
        ]);
    }

    public function listProducts(): SupplierResponse
    {
        return SupplierResponse::success([]);
    }

    public function createOrder(SupplierOrderRequest $request): SupplierResponse
    {
        return SupplierResponse::success([
            'supplier_ref' => 'E2E-'.Str::upper(Str::random(10)),
            'service_name' => 'E2E delivery',
            'price' => null,
            'quantity' => 1,
            'game' => null,
            'player_id' => $request->playerId,
            'server_id' => $request->serverId,
            'created_at' => now()->toISOString(),
        ]);
    }

    public function checkStatus(SupplierStatusCheckRequest $request): SupplierResponse
    {
        return SupplierResponse::success([
            'supplier_ref' => $request->supplierRef,
            'product_name' => 'E2E delivery',
            'status' => 'delivered',
            'serial_number' => null,
            'note' => null,
            'created_at' => now()->toISOString(),
        ]);
    }

    public function validatePlayer(string $playerId, ?string $serverId): SupplierResponse
    {
        throw new ValidationNotSupportedException(
            'FakeSupplierAdapter has no player validation.',
        );
    }
}
