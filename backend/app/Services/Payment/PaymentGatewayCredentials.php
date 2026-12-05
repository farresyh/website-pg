<?php

namespace App\Services\Payment;

/**
 * ADR-022 2026-12-04 addendum, decision 18: what a gateway's adapter
 * declares about its own credentials, so the Middleware controller only
 * calls it. Each implementation is tagged `payment-gateway-credentials`
 * in AppServiceProvider; a gateway key with no tagged implementation has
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
