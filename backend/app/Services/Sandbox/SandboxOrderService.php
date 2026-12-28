<?php

namespace App\Services\Sandbox;

use App\Jobs\FulfillOrderJob;
use App\Models\Affiliate;
use App\Models\Order;
use App\Models\Package;
use App\Models\Reseller;
use App\Services\Fulfillment\OrderFulfillmentService;
use App\Services\Fulfillment\OrderSettlementService;
use App\Services\Fulfillment\SupplierDeliveryCheckService;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\OrderDraft;
use App\Services\Order\OrderFactory;
use App\Services\Order\PaymentStatus;
use App\Services\Order\PlacedVia;
use App\Services\Pricing\OrderPricingResolver;
use App\Services\Region\RegionPrice;
use App\Services\Reseller\ResellerOrderPlacementRequest;
use App\Services\Reseller\ResellerOrderPlacementService;
use App\Support\CustomerPhone;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * ADR-160: places a test order and moves a waiting one on. Pricing, the
 * wallet debit, delivery and the refund are the same services a real order
 * goes through; only the supplier and the balance are not real.
 */
final class SandboxOrderService
{
    public const REFUND_REASON = 'Sandbox: automatic refund';

    public function __construct(
        private readonly OrderPricingResolver $pricing,
        private readonly OrderFactory $orders,
        private readonly ResellerOrderPlacementService $placement,
        private readonly SandboxWallet $wallet,
        private readonly OrderFulfillmentService $fulfillment,
        private readonly SupplierDeliveryCheckService $deliveryCheck,
        private readonly OrderSettlementService $settlement,
    ) {}

    /**
     * @param  ?Reseller  $reseller  paid from this reseller's test balance at its tier price; null = a storefront order
     *
     * @throws ValidationException when the package or the scenario cannot be played
     */
    public function place(Package $package, SandboxScenario $scenario, ?Reseller $reseller = null, string $playerId = 'sandbox-player', ?string $serverId = null): Order
    {
        $this->assertPlayable($package, $scenario, $reseller !== null);

        if ($reseller !== null) {
            $this->wallet->open($reseller);

            return $this->placement->placeOrder($reseller, new ResellerOrderPlacementRequest(
                playerId: $playerId,
                serverId: $serverId,
                costPriceSen: $package->cost_price,
                standardSellingPriceSen: $package->standard_selling_price,
                idempotencyKey: self::newKey(),
                placedVia: PlacedVia::Sandbox,
                supplierProductRef: $package->supplier_package_ref,
                gameId: $package->game_id,
                packageId: $package->id,
                supplierId: $package->supplier_id,
                scenario: $scenario,
            ))->order;
        }

        $brand = Affiliate::primary();
        $terms = $brand->storefrontPriceTerms();

        $order = $this->orders->create(new OrderDraft(
            pricing: $this->pricing->resolveStorefront(
                $package->cost_price,
                $package->standard_selling_price,
                (float) $package->markup_percent,
                $terms['markup'],
                $terms['tier'],
                null,
                RegionPrice::malaysia(),
            ),
            idempotencyKey: self::newKey(),
            customerEmail: 'sandbox@example.test',
            customerName: 'Sandbox Tester',
            customerPhone: CustomerPhone::typed('0100000000', 'MY'),
            playerId: $playerId,
            serverId: $serverId,
            affiliateId: $brand->id,
            paymentStatus: PaymentStatus::Paid,
            paidAt: now(),
            paymentMethod: 'sandbox',
            placedVia: PlacedVia::Sandbox,
            gameId: $package->game_id,
            packageId: $package->id,
            supplierId: $package->supplier_id,
            supplierProductRef: $package->supplier_package_ref,
            affiliateMarkupPct: $terms['markup'],
            scenario: $scenario,
        ));

        FulfillOrderJob::dispatch($order->fresh());

        return $order->fresh();
    }

    /**
     * Plays the next step of a waiting test order now: ends a cutoff hold,
     * gives the supplier's final answer, or pays the automatic refund. An
     * order with nothing left to happen is returned as it is. Each step is
     * applied under the order's own lock, so the sweep and an admin's click
     * cannot apply it twice.
     */
    public function advance(Order $order): Order
    {
        if (! $order->is_test || $order->sandbox === null) {
            return $order;
        }

        match (true) {
            $order->delivery_status === DeliveryStatus::NotStarted => $this->send($order),
            $order->delivery_status === DeliveryStatus::Pending => $this->deliveryCheck->check($order),
            $this->owesRefund($order) => $this->settlement->settle($order, null, self::REFUND_REASON),
            default => null,
        };

        return $order->fresh();
    }

    private function send(Order $order): void
    {
        if ($order->fulfil_not_before?->isFuture()) {
            // Moved, not cleared: that the order was held is what lets it through this time.
            $order->update(['fulfil_not_before' => now()->subSecond()]);
        }

        $this->fulfillment->fulfill($order);
    }

    private function owesRefund(Order $order): bool
    {
        return $order->sandbox?->scenario === SandboxScenario::FailedRefunded
            && $order->delivery_status === DeliveryStatus::Failed
            && ! $order->isAlreadyCompensated();
    }

    private function assertPlayable(Package $package, SandboxScenario $scenario, bool $isWallet): void
    {
        $refusal = match (true) {
            ! $package->is_active => ['package_id', 'This package is not currently active.'],
            // Their orders need a login or a rank quote, which the sandbox does not make up.
            $package->game === null || $package->game->isLoginGame() || $package->game->is_joki => ['package_id', 'The sandbox does not cover login or joki games.'],
            default => null,
        };

        if ($refusal === null && ($reason = $scenario->refusal((bool) $package->is_combo, $isWallet)) !== null) {
            $refusal = ['scenario', $reason];
        }

        if ($refusal !== null) {
            throw ValidationException::withMessages([$refusal[0] => [$refusal[1]]]);
        }
    }

    private static function newKey(): string
    {
        return 'sandbox-'.Str::ulid();
    }
}
