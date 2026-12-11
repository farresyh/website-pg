<?php

namespace App\Services\Payment;

/**
 * Canonical outgoing payment request. Amount is integer sen (same
 * convention as CheckoutTotal/PricingBreakdown/LedgerEntry) — each
 * gateway adapter owns converting to whatever unit its own API expects
 * (ADAPT-4-equivalent for payment gateways).
 */
final class PaymentRequest
{
    public function __construct(
        public readonly string $referenceId,
        public readonly int $amountSen,
        public readonly string $currency,
        public readonly string $country,
        public readonly string $channelCode,
        public readonly array $channelProperties = [],
        public readonly ?string $description = null,
        public readonly array $metadata = [],
        public readonly ?PaymentCustomer $customer = null,
        // The admin Test probe only: check channelCode against the gateway's
        // own list before creating anything (never on a customer's checkout).
        public readonly bool $verifyChannel = false,
        // ADR-022 2026-12-04 addendum, decision 6: what the customer sees in
        // the wallet (`{brand} {our reference}`); each adapter decides where it goes.
        public readonly ?string $customerReference = null,
        // ADR-022 multi-gateway review addendum, decision 8: the one page the
        // customer comes back to, which asks the server what happened (never a
        // success page). CHIP uses it for both redirects, HitPay for its one.
        public readonly ?string $returnUrl = null,
        // ADR-022 2026-12-11 Curlec addendum, decision 7: the customer's own
        // IP and browser, which Curlec's S2S requires. Set from the request
        // that starts the payment (behind Cloudflare's trusted proxies,
        // `ip()` is the customer's); null where no customer is present.
        public readonly ?string $clientIp = null,
        public readonly ?string $userAgent = null,
    ) {}
}
