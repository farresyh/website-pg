<?php

namespace App\Console\Commands\Notification;

use App\Jobs\SendOrderPaymentReceiptJob;
use App\Models\OrderPaymentReceipt;
use Illuminate\Console\Command;

/**
 * ADR-116 2026-12-06 second addendum, B: a receipt row commits with Paid,
 * so a lost dispatch (queue down, worker killed) never loses the receipt.
 * Every 10 minutes, a row still `queued` and untouched for 30 minutes is
 * queued again. 30 minutes outlasts the job's own retries (60 + 300 + 900 s),
 * so a send still retrying is not doubled; the job is unique per receipt
 * and only sends a `queued` row, and the mail API's idempotency key backs both up.
 */
final class RedispatchOrderPaymentReceiptsCommand extends Command
{
    protected $signature = 'app:redispatch-order-payment-receipts';

    protected $description = 'Queue again any order payment receipt whose send was never picked up';

    public const STALE_AFTER_MINUTES = 30;

    public function handle(): int
    {
        $stale = OrderPaymentReceipt::query()
            ->where('status', OrderPaymentReceipt::STATUS_QUEUED)
            ->where('updated_at', '<', now()->subMinutes(self::STALE_AFTER_MINUTES))
            ->pluck('id');

        foreach ($stale as $id) {
            // Touched first, so the next run waits another 30 minutes for this one.
            OrderPaymentReceipt::query()->whereKey($id)->update(['updated_at' => now()]);
            SendOrderPaymentReceiptJob::dispatch($id);
        }

        if ($stale->isNotEmpty()) {
            $this->warn("Re-queued {$stale->count()} order payment receipt(s).");
        }

        return self::SUCCESS;
    }
}
