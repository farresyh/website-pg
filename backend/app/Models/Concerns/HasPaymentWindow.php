<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;

/**
 * ADR-022 2026-12-14 second addendum, decision 3: a record whose payment
 * window is kept on it (`payment_expires_at`). A row without one (written
 * before the column, or by a raw insert) gets the config's window from its
 * `created_at`, so no sweep ever loses it. Kept on purpose, not a leftover:
 * production had no Pending row without a window on 2026-12-15, but this
 * read is what guarantees a row never stays Pending for want of one.
 */
trait HasPaymentWindow
{
    public function scopePastPaymentWindow(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->where('payment_expires_at', '<=', now())
            ->orWhere(fn (Builder $old) => $old->whereNull('payment_expires_at')
                ->where('created_at', '<=', now()->subMinutes((int) config('services.payment.payable_minutes')))));
    }
}
