<?php

namespace App\Services\Accounting;

use Illuminate\Support\Carbon;

/**
 * ADR-110 PR-B — one transaction row from a settlement `.xlsx`'s
 * per-acquirer sheet, normalized to sen. `referenceCode` is CHIP's own
 * `Reference` column — the value this platform passed as
 * `PaymentRequest::referenceId` (`order_number`/`subscription_number`/
 * `wallet_topup_attempts.reference`).
 *
 * `paymentRef` is the key a payment record stores as its payment ref, the
 * one settlement matching compares (ADR-022 2026-12-05 review, correction
 * 1): CHIP's purchase id is its transaction id; HitPay's is the charge's
 * `payment_request_id`, not the charge id.
 */
final class ParsedSettlementTransaction
{
    public function __construct(
        public readonly string $transactionId,
        public readonly string $paymentRef,
        public readonly ?string $referenceCode,
        public readonly int $amountSen,
        public readonly int $feeSen,
        public readonly int $netAmountSen,
        public readonly string $acquirer,
        public readonly Carbon $settledOn,
    ) {}
}
