<?php

namespace App\Services\Accounting;

use App\Models\PaymentSettlement;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ADR-022 2026-12-10 addendum, decision 8: the founder's Accept of a
 * settlement that does not reconcile (`variance`), with a note. Its figures
 * are already in the books (gain/loss reads every row and adjustment); the
 * Accept records that someone looked and why, and lets the month close
 * (decision 4b). It belongs to the settlement's last month (2026-12-29
 * addendum): refused once that month is closed; undone only by a Super Admin
 * (the route's gate), while it is open.
 */
final class SettlementAcceptService
{
    public function accept(PaymentSettlement $settlement, string $note, int $adminUserId): PaymentSettlement
    {
        return DB::transaction(function () use ($settlement, $note, $adminUserId) {
            $locked = PaymentSettlement::query()->whereKey($settlement->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'variance') {
                throw ValidationException::withMessages(['note' => ['Only a settlement with a difference can be accepted.']]);
            }
            AccountingPeriod::assertOpen($locked->date_to, 'note');
            $locked->update(['status' => 'accepted', 'accepted_at' => now(), 'accepted_by' => $adminUserId, 'accept_note' => trim($note)]);

            return $locked->fresh();
        });
    }

    public function undo(PaymentSettlement $settlement, string $reason, int $adminUserId): PaymentSettlement
    {
        return DB::transaction(function () use ($settlement, $reason, $adminUserId) {
            $locked = PaymentSettlement::query()->whereKey($settlement->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'accepted') {
                throw ValidationException::withMessages(['reason' => ['This settlement is not accepted.']]);
            }
            AccountingPeriod::assertOpen($locked->date_to, 'reason');
            $locked->update([
                'status' => 'variance',
                'accepted_at' => null,
                'accepted_by' => null,
                'accept_note' => sprintf('Accept undone by admin #%d on %s: %s. Earlier note: %s', $adminUserId, now()->toDateString(), trim($reason), $locked->accept_note),
            ]);

            return $locked->fresh();
        });
    }
}
