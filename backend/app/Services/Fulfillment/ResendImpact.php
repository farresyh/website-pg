<?php

namespace App\Services\Fulfillment;

use App\Models\Order;
use App\Models\Package;
use Illuminate\Validation\ValidationException;

/**
 * ADR-105 2026-10-06 decision 12 — what one resend of an order to one
 * package would do, as `OrderResendService::preflight()` computes it.
 * The controller's synchronous check, the locked write and the admin
 * preview all read this one object, so no caller re-derives a rule.
 *
 * ADR-147 decision 12: `of()` is the money core and `apply()` the swap
 * write, shared by the admin resend and the automatic failover, so a
 * package swap has one formula whoever makes it.
 */
final readonly class ResendImpact
{
    public const LOSS_MESSAGE = 'This resend would result in a loss — the package\'s catalog cost now exceeds what was actually collected for this order. Provide an override reason to proceed anyway and accept the loss.';

    public function __construct(
        public int $costPriceSen,
        public int $costDiffSen,
        public int $affiliateProfitSen,
        public int $platformProfitSen,
        public ?string $blockedField = null,
        public ?string $blockedReason = null,
    ) {}

    /**
     * Decisions 9-10: one profit rule for every basis — the affiliate's
     * checkout share is kept, and the platform takes whatever is left of
     * what the customer actually paid after this package's catalog cost.
     */
    public static function of(Order $order, Package $target, ?string $blockedField = null, ?string $blockedReason = null): self
    {
        // ADR-126 decision 9: a joki order's cost is the penjoki's agreed
        // payout, never its package's (unread) price fields.
        $costPriceSen = $order->isJoki() ? $order->cost_price : $target->cost_price;

        return new self(
            costPriceSen: $costPriceSen,
            costDiffSen: $costPriceSen - $order->cost_price,
            affiliateProfitSen: $order->affiliate_profit,
            platformProfitSen: Order::residualProfit($order->selling_price, $costPriceSen, $order->affiliate_profit),
            blockedField: $blockedField,
            blockedReason: $blockedReason,
        );
    }

    /**
     * Decision 13: cost_price follows the package actually sent;
     * selling_price/final_amount/transaction_fee never move (ADR-017
     * decision 2). affiliate_profit is unchanged by definition (decision
     * 10) and so is not written. The caller holds the order's row lock.
     */
    public function apply(Order $locked, Package $target): void
    {
        $locked->update([
            'package_id' => $target->id,
            'supplier_id' => $target->supplier_id,
            'supplier_product_ref' => $target->supplier_package_ref,
            'cost_price' => $this->costPriceSen,
            'platform_profit' => $this->platformProfitSen,
        ]);
    }

    /** Decision 11 — a loss on catalog cost needs a reason, on every basis. */
    public function overrideRequired(): bool
    {
        return $this->platformProfitSen < 0;
    }

    /** @throws ValidationException */
    public function assertAllowed(?string $overrideReason): void
    {
        if ($this->blockedReason !== null) {
            throw ValidationException::withMessages([$this->blockedField => [$this->blockedReason]]);
        }

        if ($this->overrideRequired() && trim((string) $overrideReason) === '') {
            throw ValidationException::withMessages(['override_reason' => [self::LOSS_MESSAGE]]);
        }
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'cost_price' => $this->costPriceSen,
            'cost_diff' => $this->costDiffSen,
            'affiliate_profit' => $this->affiliateProfitSen,
            'platform_profit' => $this->platformProfitSen,
            'override_required' => $this->overrideRequired(),
            'blocked_reason' => $this->blockedReason,
        ];
    }
}
