<?php

namespace App\Services\Pricing;

use App\Models\PaymentMethod;
use App\Services\Payment\PaymentGatewayFactory;
use App\Services\Payment\PaymentSurface;
use RuntimeException;

/**
 * SET-11: resolves the configured fee rate for a channel from the
 * `payment_methods` table (2026-07-25 — replaces the
 * config/checkout.php stopgap; see that migration's own doc comment
 * for why this is admin-curated rather than synced). Callers
 * (CreateCheckoutRequest) validate `channel_code` exists and
 * `is_active` in that table before this is ever reached, so a missing
 * row here means a race (deactivated between validation and this
 * call), not a bad client request.
 */
final class PaymentMethodFeeResolver
{
    public function __construct(private readonly PaymentGatewayFactory $gateways) {}

    public function resolve(string $channelCode, PaymentSurface $surface, string $currency = 'MYR'): PaymentMethodFeeConfig
    {
        $paymentMethod = PaymentMethod::chargeableForChannel($channelCode, $surface, $currency)
            ->first();

        if ($paymentMethod === null) {
            throw new RuntimeException("No active payment method for channel_code: {$channelCode}");
        }

        return new PaymentMethodFeeConfig(
            percentageRate: (float) $paymentMethod->percentage_rate,
            flatFeeMinor: (int) $paymentMethod->flat_fee_minor,
            rounding: $this->gateways->feeRounding($paymentMethod->gateway),
            minOrderMinor: (int) $paymentMethod->min_order_minor,
            minFeeMinor: (int) $paymentMethod->min_fee_minor,
            maxOrderMinor: $paymentMethod->max_order_minor,
            bands: collect($paymentMethod->fee_bands ?? [])->sortBy('from_minor')->values()->all(),
            currency: $paymentMethod->currency,
        );
    }
}
