<?php

namespace App\Services\Payment;

use App\Services\Order\PaymentStatus;

/**
 * Canonical parsed webhook event. Reuses the existing PaymentStatus
 * enum (App\Services\Order) rather than inventing a parallel one — a
 * webhook event's whole purpose is to drive that same state machine.
 */
final class PaymentWebhookEvent
{
    public function __construct(
        public readonly string $eventType,
        public readonly string $referenceId,
        public readonly string $paymentRequestId,
        public readonly PaymentStatus $status,
        // ADR-154 2026-12-14 addendum: what the gateway says was paid; null when it named no amount.
        public readonly ?Charge $charge,
        public readonly ?string $failureCode = null,
        // ADR-127 F1/F2: CHIP's own paid time (Unix) and fee, when it sent them.
        public readonly ?int $paidOn = null,
        public readonly ?int $feeSen = null,
        // ADR-022 2026-12-19 Fiuu addendum, decision 10: the gateway's id for this one
        // payment, when one record can be paid by more than one (Fiuu's `tranID`).
        public readonly ?string $transactionId = null,
    ) {}
}
