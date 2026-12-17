<?php

namespace Tests\Concerns;

use App\Models\PaymentMethod;

/**
 * ADR-154 2026-12-17 addendum (sold in): a plan is sold only where a method
 * offered on Membership can take its fee. A test that expects Membership to
 * show adds one method for the currency; the test DB seeds none.
 */
trait OffersMembershipPayment
{
    protected function offerMembershipPayment(string $currency = 'MYR', string $channelCode = 'fpx_m'): PaymentMethod
    {
        return PaymentMethod::query()->create([
            'channel_code' => $channelCode, 'label' => "Membership method {$currency}",
            'category' => 'fpx', 'gateway' => 'chip', 'currency' => $currency, 'is_active' => true,
            'percentage_rate' => 0, 'flat_fee_minor' => 0, 'min_order_minor' => 0,
            'offered_storefront' => false, 'offered_membership' => true, 'offered_reseller_topup' => false,
        ]);
    }
}
