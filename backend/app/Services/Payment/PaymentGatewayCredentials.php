<?php

namespace App\Services\Payment;

use App\Services\Pricing\FeeRounding;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ADR-022 2026-12-04 addendum, decision 18: what a gateway's adapter
 * declares about its own credentials, so the Middleware controller only
 * calls it. Each implementation is tagged `payment-gateway-credentials`
 * in PaymentServiceProvider; a gateway key with no tagged implementation has
 * no credentials screen (404).
 */
interface PaymentGatewayCredentials
{
    /** The `payment_gateways.gateway_key` / PaymentGatewayFactory key. */
    public function gatewayKey(): string;

    /** How the gateway is written for people (ADR-022 multi-gateway review addendum, decision 7). */
    public function displayName(): string;

    /**
     * Where this gateway's settlements come from (decision 7):
     * `upload` (an admin uploads the gateway's file) or `sync` (read from
     * the gateway's API). The settlements page gives each its own tab.
     */
    public function settlementSource(): string;

    /**
     * Whether this gateway's webhook acts only on a paid event, leaving every
     * other status to the status poll (HitPay, ADR-022 2026-12-04 addendum,
     * decision 10). The one webhook controller reads it.
     */
    public function webhookActsOnPaidOnly(): bool;

    /**
     * Whether the gateway itself reports that a payment ran out of time.
     * When false (Curlec), the record's own payment window decides it,
     * through `PaymentGatewayFactory::lookup()` (ADR-022 2026-12-14 second
     * addendum, decision 4).
     */
    public function reportsExpiry(): bool;

    /**
     * Whether the gateway switches its webhook off after failed deliveries
     * (Curlec: any non-2xx for 24 hours). Such a gateway is answered 2xx once
     * the signature is valid, and an event matching no record raises an alert
     * instead (ADR-022 2026-12-11 Curlec addendum, decision 14).
     */
    public function webhookDisablesAfterFailures(): bool;

    /**
     * How the gateway rounds its percentage cut to whole sen, so the
     * customer's surcharge equals what the gateway takes (build-log
     * 2026-12-11: CHIP half up, HitPay down, Curlec up).
     */
    public function feeRounding(): FeeRounding;

    /**
     * ADR-022 2026-12-19 Fiuu addendum, decision 14: the webhook's answer as
     * this gateway needs it. Every gateway but Fiuu passes `$answer` through.
     */
    public function acknowledge(Request $request, JsonResponse $answer): Response;

    /**
     * The fields stored in `payment_gateways.api_config`, in display order.
     * A secret field is never sent back to the panel.
     *
     * @return list<array{key: string, label: string, secret: bool, placeholder: ?string}>
     */
    public function fields(): array;

    /**
     * A cheap authenticated call against the given config (just saved,
     * never the live binding's).
     *
     * @param  array<string, mixed>  $apiConfig
     * @return array{connection_ok: bool, error: ?string}
     */
    public function probe(array $apiConfig): array;
}
