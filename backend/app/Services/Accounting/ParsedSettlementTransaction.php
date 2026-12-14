<?php

namespace App\Services\Accounting;

use App\Services\Payment\Charge;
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
 *
 * ADR-154 decision 15, the seam's contract for every source: `amountSen`,
 * `feeSen` and `netAmountSen` are the MYR the gateway settles; `charged` is
 * what the payer paid, in its own currency. It is required, never defaulted,
 * so a source cannot book a foreign charge as MYR by forgetting it.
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
        public readonly Charge $charged,
    ) {}

    /** The same row with our own match key, every other field kept. */
    public function withPaymentRef(string $paymentRef): self
    {
        return new self($this->transactionId, $paymentRef, $this->referenceCode, $this->amountSen, $this->feeSen, $this->netAmountSen, $this->acquirer, $this->settledOn, $this->charged);
    }
}
