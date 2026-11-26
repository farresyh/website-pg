<?php

namespace App\Models\Concerns;

use BackedEnum;

/**
 * A checkout attempt (wallet top-up, membership subscription) leaves
 * `pending` exactly once (item 63, 2026-10-04). Every Failed/Expired
 * write — CHIP webhook, reconcile commands, gateway-call failure — goes
 * through this one conditional UPDATE, so an answer read before a Paid
 * one committed can never overwrite it. Paid itself is written by the
 * services' own locked completion (completeTopup / completePaidAttempt),
 * which honours a late payment.
 */
trait LeavesPendingOnce
{
    /** @param  array<string, mixed>  $also  columns written in the same conditional update (ADR-135 2026-11-26: the end cause) */
    public function leavePending(BackedEnum $status, array $also = []): bool
    {
        $updated = static::query()
            ->whereKey($this->getKey())
            ->where('status', 'pending')
            ->update(['status' => $status->value, ...$also]);

        if ($updated === 0) {
            return false;
        }

        $this->forceFill(['status' => $status, ...$also]);
        $this->syncOriginalAttributes(['status', ...array_keys($also)]);

        return true;
    }
}
