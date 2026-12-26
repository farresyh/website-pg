<?php

namespace App\Services\Fulfillment;

use App\Jobs\CheckSupplierDeliveryJob;
use App\Models\Order;

/**
 * The first check on an attempt whose outcome is unknown, for a supplier that
 * answers a known reference with its stored result (ADR-102 2026-09-29
 * addendum). The reconcile sweep is the backup.
 */
final class RecoveryPoll
{
    /**
     * Kept on the order (and so on its ADR-106 attempt row) wherever an
     * ambiguous outcome was parked at Pending instead of NeedsReview: the
     * audit trail for decision 8.
     */
    public const NOTE = 'Ambiguous outcome — Pending, re-polled with the same reference (supplier replays a known ref).';

    /** Digiflazz: don't re-check a ref within 1 minute; the breaker cools down in 60s. */
    private const DELAY_MINUTES = 2;

    public function schedule(Order $order): void
    {
        CheckSupplierDeliveryJob::dispatch($order)->delay(now()->addMinutes(self::DELAY_MINUTES));
    }
}
