<?php

namespace App\Jobs;

use App\Jobs\Concerns\RetriesCustomerEmail;
use App\Models\OrderPaymentReceipt;
use App\Services\Mail\TransactionalMailer;
use App\Services\Notification\OrderPaymentReceiptMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Sends one order payment receipt (ADR-116 2026-12-06 addendum, decisions
 * 11–15; second addendum, A–C). The row was written with Paid; this job
 * only sends a `queued` row, on the `default` lane, with an idempotency
 * key, so a retry after a timed-out send is not a second email. Retried and
 * alerted by `RetriesCustomerEmail`; `app:redispatch-order-payment-receipts`
 * picks up a row whose dispatch was lost.
 */
final class SendOrderPaymentReceiptJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RetriesCustomerEmail, SerializesModels;

    /** Holds the lock if a queued job is lost; the sweep re-dispatches after it expires. */
    public int $uniqueFor = 3600;

    public function __construct(public readonly int $receiptId)
    {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return (string) $this->receiptId;
    }

    public function handle(TransactionalMailer $mailer): void
    {
        $receipt = OrderPaymentReceipt::query()->with('order.affiliate')->find($this->receiptId);

        if ($receipt === null || $receipt->status !== OrderPaymentReceipt::STATUS_QUEUED) {
            return;
        }

        $branding = $mailer->brandingFor($receipt->order->affiliate);
        $message = OrderPaymentReceiptMessage::build($receipt, $branding);

        $receipt->increment('attempts');

        try {
            $mailer->sendView(
                $receipt->email,
                $message['subject'],
                'emails.order-payment-receipt',
                $message['data'],
                $branding['storeName'],
                'order-payment-receipt:'.$receipt->order->order_number,
            );
        } catch (Throwable $e) {
            $receipt->update(['error' => $e->getMessage()]);

            throw $e;
        }

        $receipt->update(['status' => OrderPaymentReceipt::STATUS_SENT, 'sent_at' => now(), 'error' => null]);
    }

    protected function markEmailFailed(?Throwable $e): void
    {
        OrderPaymentReceipt::query()
            ->whereKey($this->receiptId)
            ->where('status', OrderPaymentReceipt::STATUS_QUEUED)
            ->update(['status' => OrderPaymentReceipt::STATUS_FAILED, 'error' => $e?->getMessage() ?? 'Send failed']);
    }
}
