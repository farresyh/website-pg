<?php

namespace App\Services\Payment;

use App\Services\Order\PaymentStatus;
use Carbon\CarbonInterface;

/**
 * Canonical shape every payment gateway adapter normalizes into —
 * same pattern as App\Services\Supplier\SupplierResponse, kept as a
 * separate type so the Payment and Supplier adapter families stay
 * decoupled from each other.
 *
 * `status` is a typed PaymentStatus, not a raw gateway string, so a
 * business-logic consumer (ReconcilePendingPaymentsCommand) can never
 * end up matching against one gateway's specific status vocabulary
 * (Xendit's SUCCEEDED/EXPIRED/... vs. CHIP's paid/error/...) — every
 * PaymentGateway::createPayment()/getPayment() implementation is
 * forced by the type system to translate its own raw status into this
 * enum before returning, the same normalize-at-the-adapter discipline
 * parseWebhookEvent() already had (ADR-006's SupplierAdapter
 * philosophy, applied here after a real gap was found while building
 * ChipGateway — see ADR-022's newest addendum). The raw gateway string
 * can still be carried inside `data` for logging/diagnostics; it must
 * never be what a caller branches on.
 */
final class PaymentResponse
{
    private function __construct(
        public readonly bool $success,
        public readonly mixed $data,
        public readonly ?PaymentStatus $status,
        public readonly ?string $errorCode,
        public readonly ?string $errorMessage,
    ) {}

    public static function success(mixed $data, ?PaymentStatus $status = null): self
    {
        return new self(true, $data, $status, null, null);
    }

    /**
     * ADR-110 2026-10-29 addendum: the gateway answered, the answer is a
     * failure, and that failure cannot be retried (`failure_is_final`).
     */
    public function isFinalFailure(): bool
    {
        return $this->success
            && $this->status === PaymentStatus::Failed
            && is_array($this->data)
            && ($this->data['failure_is_final'] ?? false) === true;
    }

    /**
     * ADR-135 decision 6: the purchase ended because its time ran out
     * (`ended_by_expiry`), as opposed to a cancel, a bank failure or a
     * fraud block. Names an ended attempt Expired rather than Failed.
     */
    public function endedByExpiry(): bool
    {
        return $this->isFinalFailure() && ($this->data['ended_by_expiry'] ?? false) === true;
    }

    /**
     * ADR-022 2026-12-14 second addendum, decision 4: for a gateway that never
     * reports expiry, a payment still unpaid once its window has passed ended
     * by expiry. A payment in progress (`in_progress`: Curlec's authorized,
     * whose capture follows) is left Pending; so is any record with no window.
     */
    public function expiredAfter(?CarbonInterface $payableUntil): self
    {
        if (! $this->success || $this->status !== PaymentStatus::Pending || ! is_array($this->data)
            || ($this->data['in_progress'] ?? false) === true
            || $payableUntil === null || $payableUntil->isFuture()) {
            return $this;
        }

        return self::success(
            ['status' => 'expired', 'failure_is_final' => true, 'ended_by_expiry' => true] + $this->data,
            PaymentStatus::Failed,
        );
    }

    public static function failure(string $errorCode, string $errorMessage): self
    {
        return new self(false, null, null, $errorCode, $errorMessage);
    }
}
