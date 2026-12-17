<?php

namespace App\Services\Membership;

use App\Models\MembershipPlan;
use App\Models\PaymentMethod;
use App\Services\Payment\PaymentSurface;
use App\Services\Pricing\PaymentMethodFeeResolver;
use Illuminate\Support\Collection;

/**
 * ADR-154 2026-12-17 addendum (sold in): a plan is sold in a currency when it
 * has a price there and at least one method offered on Membership in that
 * currency takes its fee. A price alone is not enough: Singapore's only method
 * is PayNow, a QR, and a QR is offered on the storefront only (ADR-022
 * 2026-12-14 second addendum, decision 9), so a Pass shown there could not be
 * paid. Every storefront reader of "which plans are sold here" reads `in()`:
 * the brand's capabilities, the catalog's anchor plan, the membership
 * endpoints and the buyer promo.
 */
final readonly class SellableMembershipPlans
{
    public function __construct(private PaymentMethodFeeResolver $fees) {}

    /** @return Collection<int, MembershipPlan> */
    public function in(string $currency): Collection
    {
        $channels = $this->offeredChannels($currency);

        return MembershipPlan::pricedIn($currency)
            ->filter(fn (MembershipPlan $plan) => $this->payableChannels($plan, $currency, $channels)->isNotEmpty())
            ->values();
    }

    /**
     * The channels that can take this plan's fee in `$currency`: offered on
     * Membership, and the order limit takes the fee (ADR-022 2026-12-11
     * PayLater addendum, decision 8). Empty where the plan has no price there.
     *
     * @param  Collection<int, string>|null  $channels  the offered channels, when the caller already read them
     * @return Collection<int, string>
     */
    public function payableChannels(MembershipPlan $plan, string $currency, ?Collection $channels = null): Collection
    {
        $fee = $plan->priceIn($currency)['fee_minor'] ?? null;

        if ($fee === null) {
            return collect();
        }

        return ($channels ?? $this->offeredChannels($currency))
            ->filter(fn (string $channelCode) => $this->fees->resolve($channelCode, PaymentSurface::Membership, $currency)->allowsAmount($fee))
            ->values();
    }

    /** @return Collection<int, string> */
    private function offeredChannels(string $currency): Collection
    {
        return PaymentMethod::query()->offered(PaymentSurface::Membership, $currency)->pluck('channel_code');
    }
}
