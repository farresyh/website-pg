<?php

namespace App\Services\Payment;

use App\Services\Accounting\PayoutSource;
use App\Services\Pricing\FeeRounding;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves a PaymentGateway implementation by name, keyed on
 * `payment_methods.gateway` — the per-channel widening of ADR-001's
 * originally single-gateway seam (see the create_payment_methods_table
 * migration's doc comment for why). Only `'chip'` is bound today, as
 * `payment-gateway.chip` in PaymentServiceProvider (ADR-022's 2026-09-01
 * addendum removed Xendit); any other value throws rather than
 * silently defaulting, since that would misroute a real payment to the
 * wrong processor. The factory is kept even with one gateway because a
 * future multi-region ADR would re-add a second one — added here only
 * once it's actually researched and built against its real API, this
 * factory does not speculate on that shape (ADR-006 discipline).
 *
 * Resolves through the container (by a `payment-gateway.<name>`
 * binding key) rather than constructing adapters directly, so tests
 * can rebind a single fake per gateway and have both this factory and
 * the plain `PaymentGateway::class` default binding pick it up
 * uniformly (see ChipWebhookControllerTest / CheckoutControllerTest).
 */
final class PaymentGatewayFactory
{
    public function __construct(private readonly Container $container) {}

    public function make(string $gateway): PaymentGateway
    {
        $key = "payment-gateway.{$gateway}";

        if (! $this->container->bound($key)) {
            throw new UnsupportedPaymentGatewayException(
                "No PaymentGateway implementation for gateway: {$gateway}",
            );
        }

        return $this->container->make($key);
    }

    /**
     * Every gateway this platform has: the keys of the tagged credential
     * declarations (ADR-022 2026-12-04 addendum, decision 18), sorted. The
     * accounting reads it to give each gateway its own "paid, not settled"
     * line (decision 24).
     *
     * @return list<string>
     */
    /** A gateway's name for people, from its declaration; the key upper-cased when it has none. */
    public function displayName(string $gateway): string
    {
        foreach ($this->container->tagged('payment-gateway-credentials') as $declared) {
            if ($declared->gatewayKey() === $gateway) {
                return $declared->displayName();
            }
        }

        return strtoupper($gateway);
    }

    /** Decision 10: whether `$gateway`'s webhook acts only on a paid event; false for an undeclared gateway. */
    /**
     * The gateway's answer for a payment that belongs to a record (an order,
     * a membership attempt, a top-up), read against the record's payment
     * window. A gateway that never reports expiry (`reportsExpiry()` false)
     * has a still-unpaid payment ended by expiry once the window has passed
     * (ADR-022 2026-12-14 second addendum, decision 4). Every reader that
     * acts on an ended payment comes through here.
     */
    public function lookup(string $gateway, string $paymentRef, ?CarbonInterface $payableUntil): PaymentResponse
    {
        $answer = $this->make($gateway)->getPayment($paymentRef);

        return $this->declared($gateway)?->reportsExpiry() === false ? $answer->expiredAfter($payableUntil) : $answer;
    }

    public function webhookActsOnPaidOnly(string $gateway): bool
    {
        return $this->declared($gateway)?->webhookActsOnPaidOnly() ?? false;
    }

    /** Curlec addendum, decision 14: whether `$gateway` switches its webhook off after failures; false for an undeclared gateway. */
    public function webhookDisablesAfterFailures(string $gateway): bool
    {
        foreach ($this->container->tagged('payment-gateway-credentials') as $declared) {
            if ($declared->gatewayKey() === $gateway) {
                return $declared->webhookDisablesAfterFailures();
            }
        }

        return false;
    }

    /** Decision 14 of the Fiuu addendum: the webhook's answer in the form `$gateway` needs. */
    public function acknowledge(string $gateway, Request $request, JsonResponse $answer): Response
    {
        return $this->declared($gateway)?->acknowledge($request, $answer) ?? $answer;
    }

    /** How `$gateway` rounds its cut (build-log 2026-12-11); half up, today's rule, for an undeclared gateway. */
    public function feeRounding(string $gateway): FeeRounding
    {
        foreach ($this->container->tagged('payment-gateway-credentials') as $declared) {
            if ($declared->gatewayKey() === $gateway) {
                return $declared->feeRounding();
            }
        }

        return FeeRounding::HalfUp;
    }

    /**
     * Every declared gateway with its name and settlement source, sorted by
     * key: the settlements page's tabs.
     *
     * @return list<array{key: string, name: string, settlement_source: string}>
     */
    public function settlementGateways(): array
    {
        $gateways = [];
        foreach ($this->container->tagged('payment-gateway-credentials') as $declared) {
            $gateways[] = ['key' => $declared->gatewayKey(), 'name' => $declared->displayName(), 'settlement_source' => $declared->settlementSource()];
        }
        usort($gateways, fn (array $a, array $b) => strcmp($a['key'], $b['key']));

        return $gateways;
    }

    /** ADR-022 2026-12-10 addendum: a "sync" gateway's payouts API, bound as `payout-source.{key}`; null for any other. */
    public function payoutSource(string $gateway): ?PayoutSource
    {
        $key = "payout-source.{$gateway}";

        return $this->container->bound($key) ? $this->container->make($key) : null;
    }

    public function keys(): array
    {
        $keys = [];
        foreach ($this->container->tagged('payment-gateway-credentials') as $declared) {
            $keys[] = $declared->gatewayKey();
        }
        sort($keys);

        return $keys;
    }

    private function declared(string $gateway): ?PaymentGatewayCredentials
    {
        foreach ($this->container->tagged('payment-gateway-credentials') as $declared) {
            if ($declared->gatewayKey() === $gateway) {
                return $declared;
            }
        }

        return null;
    }
}
