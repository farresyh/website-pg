<?php

namespace App\Services\Reseller;

use App\Services\Order\PlacedVia;
use App\Services\Sandbox\SandboxScenario;

/**
 * Inputs ResellerOrderPlacementService needs to place a wallet-debited
 * order. Mirrors CheckoutRequest's own shape (game_id/package_id/
 * supplier_id/supplier_product_ref accepted as already-resolved values —
 * resolving them from the catalog is the caller's problem). Built once
 * here for both future callers (ADR-074 Reseller API, ADR-075 Reseller
 * Bot) to share — the same pattern CheckoutRequest already established
 * for API/storefront callers of CheckoutService.
 */
final class ResellerOrderPlacementRequest
{
    public function __construct(
        public readonly string $playerId,
        public readonly ?string $serverId,
        public readonly int $costPriceSen,
        public readonly int $standardSellingPriceSen,
        public readonly string $idempotencyKey,
        /** ADR-104 R16: which reseller channel (API or Bot) placed it. */
        public readonly PlacedVia $placedVia,
        public readonly ?string $supplierProductRef = null,
        public readonly ?int $gameId = null,
        public readonly ?int $packageId = null,
        public readonly ?int $supplierId = null,
        /**
         * ADR-084 PR-1 decision 5: sha256 of the semantic order payload,
         * set only by the Reseller API channel. Null (Bot channel) skips
         * the same-key-different-payload conflict check entirely.
         */
        public readonly ?string $payloadHash = null,
        /**
         * ADR-074 2026-10-08 addendum: optional ceiling on the charged
         * price. Null (Bot channel, or an API caller that omits it)
         * accepts the live price. Not part of `payloadHash`.
         */
        public readonly ?int $maxPriceSen = null,
        /** ADR-160: set = a test order, paid from the reseller's test balance and never sent to a supplier. */
        public readonly ?SandboxScenario $scenario = null,
    ) {}

    /**
     * ADR-084 PR-1 decision 5: the idempotency payload hash covers the
     * semantic order inputs only — not the key itself, and not any transport
     * noise. Nor `maxPriceSen`: it guards a charge, it isn't the order's
     * identity (ADR-074 2026-10-08 addendum), and leaving it out keeps stored
     * hashes valid. Field order is fixed for the same reason.
     */
    public static function hashPayload(string $productCode, string $playerId, ?string $serverId): string
    {
        return hash('sha256', json_encode([
            'product_code' => $productCode,
            'player_id' => $playerId,
            'server_id' => $serverId,
        ], JSON_THROW_ON_ERROR));
    }
}
