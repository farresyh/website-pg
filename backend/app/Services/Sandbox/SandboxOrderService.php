<?php

namespace App\Services\Sandbox;

use App\Jobs\FulfillOrderJob;
use App\Models\Affiliate;
use App\Models\Order;
use App\Models\Package;
use App\Models\Reseller;
use App\Services\Fulfillment\OrderFulfillmentService;
use App\Services\Fulfillment\OrderResendService;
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
        private readonly OrderResendService $resend,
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
        match ($this->nextStep($order)) {
            SandboxStep::Send => $this->send($order),
            SandboxStep::Answer => $this->deliveryCheck->check($order),
            SandboxStep::Refund => $this->settlement->settle($order, null, self::REFUND_REASON),
            null => null,
        };

        return $order->fresh();
    }

    /** What advance() would do now; null when nothing is left to happen. */
    public function nextStep(Order $order): ?SandboxStep
    {
        return match (true) {
            ! $order->is_test, $order->sandbox === null => null,
            $order->delivery_status === DeliveryStatus::NotStarted => SandboxStep::Send,
            $order->delivery_status === DeliveryStatus::Pending => SandboxStep::Answer,
            $this->owesRefund($order) => SandboxStep::Refund,
            default => null,
        };
    }

    /**
     * Sends a failed, unclear or partly delivered test order again, with a new
     * scenario. The same two paths as a real order: a package goes through
     * OrderResendService, a combo retries its undelivered parts.
     *
     * @throws ValidationException when a real order in this state could not be sent again either
     */
    public function replay(Order $order, SandboxScenario $scenario, ?Package $package, ?string $overrideReason, string $by): Order
    {
        $package ??= $order->package ?? throw ValidationException::withMessages(['package_id' => ['The package of this order is gone. Choose another one.']]);

        $refusal = $scenario === SandboxScenario::Cutoff
            ? 'A cutoff holds an order before its first send. Place a new test order to see it.'
            : $scenario->refusal($order->isCombo(), $order->wallet_reseller_id !== null);

        if ($refusal !== null) {
            throw ValidationException::withMessages(['scenario' => [$refusal]]);
        }

        // Before the scenario is changed, so a refused replay leaves the order as it was.
        if ($order->isCombo()) {
            $this->assertComboCanRetry($order, $package);
        } else {
            $this->resend->preflight($order, $package)->assertAllowed($overrideReason);
        }

        $order->sandbox()->updateOrCreate([], ['scenario' => $scenario]);
        $order->unsetRelation('sandbox');

        return ($order->isCombo()
            ? $this->fulfillment->fulfill($order, $by)
            : $this->resend->resend($order, $package, null, $by, overrideReason: $overrideReason))->fresh();
    }

    private function assertComboCanRetry(Order $order, Package $package): void
    {
        $refusal = match (true) {
            $package->id !== $order->package_id => ['package_id', 'A combo keeps its package. Send it again as it is.'],
            ! in_array($order->delivery_status, [DeliveryStatus::Failed, DeliveryStatus::NeedsReview, DeliveryStatus::PartiallyDelivered], true) => ['delivery_status', 'Only a failed, partly delivered or needs-review order can be sent again.'],
            $order->isAlreadyCompensated() => ['delivery_status', 'This order was already refunded, so it cannot be sent again.'],
            default => null,
        };

        if ($refusal !== null) {
            throw ValidationException::withMessages([$refusal[0] => [$refusal[1]]]);
        }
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
        return in_array($order->sandbox?->scenario, SandboxScenario::REFUNDS_ITSELF, true)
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
