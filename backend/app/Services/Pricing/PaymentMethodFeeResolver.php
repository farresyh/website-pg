<?php

namespace App\Services\Pricing;

use App\Models\PaymentMethod;
use App\Services\Payment\Charge;
use App\Services\Payment\PaymentGatewayFactory;
use App\Services\Payment\PaymentSurface;
use App\Support\Money;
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
    public function __construct(
        private readonly PaymentGatewayFactory $gateways,
        private readonly CheckoutTotalService $total,
    ) {}

    public function resolve(string $channelCode, PaymentSurface $surface, string $currency): PaymentMethodFeeConfig
    {
        $paymentMethod = PaymentMethod::chargeableForChannel($channelCode, $surface, $currency)
            ->first();

        if ($paymentMethod === null) {
            throw new RuntimeException("No active payment method for channel_code: {$channelCode}");
        }

        return $this->configFor($paymentMethod);
    }

    /**
     * ADR-154 2026-12-16 PR 7b addendum, point 14: for each method offered,
     * whether it takes this fee base and the fee it adds, by checkout's own
     * calculation (minimum, maximum with the fee, bands, the gateway's
     * rounding). The storefront's picker computes neither (ORD-9).
     *
     * @return list<array{channel_code: string, fits: bool, transaction_fee_money: array{minor: int, currency: string, display: string}|null}>
     */
    public function eachOffered(int $feeBaseMinor, PaymentSurface $surface, string $currency): array
    {
        return PaymentMethod::query()->offered($surface, $currency)->get()
            ->map(function (PaymentMethod $method) use ($feeBaseMinor, $currency) {
                try {
                    // A fee base of 0 is a full voucher cover: no gateway, no fee (ADR-024 decision 5).
                    $fee = $feeBaseMinor === 0 ? 0 : $this->total->calculate($feeBaseMinor, 0, $this->configFor($method))->transactionFee;
                } catch (PaymentAmountOutsideLimitsException) {
                    $fee = null;
                }

                return [
                    'channel_code' => $method->channel_code,
                    'fits' => $fee !== null,
                    'transaction_fee_money' => $fee === null ? null : Money::json(new Charge($currency, $fee)),
                ];
            })
            ->values()
            ->all();
    }

    private function configFor(PaymentMethod $paymentMethod): PaymentMethodFeeConfig
    {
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
