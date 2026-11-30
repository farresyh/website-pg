<?php

namespace App\Services\Ledger;

use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

final class LedgerService
{
    /**
     * Every public method accepts the LedgerOwnerType enum OR the raw
     * string it wraps — new code (ADR-059) passes the enum, every caller
     * that predates it keeps working unchanged. Normalized to the string
     * literal at the persistence boundary, which is what the columns have
     * always stored (ADR-002).
     */
    public function openAccount(LedgerOwnerType|string $ownerType, ?int $ownerId): LedgerAccount
    {
        return LedgerAccount::query()->firstOrCreate([
            'owner_type' => LedgerOwnerType::coerce($ownerType)->value,
            'owner_id' => $ownerId,
        ]);
    }

    public function balance(LedgerOwnerType|string $ownerType, ?int $ownerId, ?\DateTimeInterface $before = null): int
    {
        return (int) LedgerEntry::query()
            ->where('owner_type', LedgerOwnerType::coerce($ownerType)->value)
            ->where('owner_id', $ownerId)
            // created_at is stored in UTC; a Carbon in another zone would bind its local clock.
            ->when($before !== null, fn ($q) => $q->where('created_at', '<', CarbonImmutable::instance($before)->utc()))
            ->sum('amount');
    }

    /**
     * Batched balance lookup for a list of same-type owners — one grouped
     * query instead of one `balance()` call per owner (ADR-058 58b's
     * affiliate table renders an earnings balance per row). Owners with no
     * ledger entries are returned as `0`, so the result always has a key
     * for every id passed in.
     *
     * @param  list<int>  $ownerIds
     * @return array<int, int>
     */
    public function balances(LedgerOwnerType|string $ownerType, array $ownerIds): array
    {
        if ($ownerIds === []) {
            return [];
        }

        $sums = LedgerEntry::query()
            ->where('owner_type', LedgerOwnerType::coerce($ownerType)->value)
            ->whereIn('owner_id', $ownerIds)
            ->groupBy('owner_id')
            ->selectRaw('owner_id, SUM(amount) as total')
            ->pluck('total', 'owner_id');

        $out = [];
        foreach ($ownerIds as $id) {
            $out[$id] = (int) ($sums[$id] ?? 0);
        }

        return $out;
    }

    /**
     * Additions are always safe — no "insufficient" failure mode, so no
     * locking is needed here (unlike withdraw()).
     */
    public function credit(
        LedgerOwnerType|string $ownerType,
        ?int $ownerId,
        int $amount,
        string $type,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?int $createdBy = null,
        ?string $reason = null,
        ?string $idempotencyKey = null,
    ): LedgerEntry {
        return $this->write($ownerType, $ownerId, $amount, $type, $referenceType, $referenceId, $createdBy, $reason, $idempotencyKey);
    }

    /**
     * The one insert. `$at` is only ever a `now()` the caller took in this
     * same call (ADR-152 decision 10), so a row is never backdated;
     * `created_at` is not fillable, and a set one is kept by save().
     */
    private function write(
        LedgerOwnerType|string $ownerType,
        ?int $ownerId,
        int $amount,
        string $type,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?int $createdBy = null,
        ?string $reason = null,
        ?string $idempotencyKey = null,
        ?CarbonInterface $at = null,
    ): LedgerEntry {
        $entry = (new LedgerEntry)->fill([
            'owner_type' => LedgerOwnerType::coerce($ownerType)->value,
            'owner_id' => $ownerId,
            'type' => $type,
            'amount' => $amount,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'created_by' => $createdBy,
            'reason' => $reason,
            'idempotency_key' => $idempotencyKey,
        ]);
        if ($at !== null) {
            $entry->forceFill(['created_at' => $at]);
        }
        $entry->save();

        return $entry;
    }

    /**
     * The two `order_profit` rows (PRD §8): platform and the order's
     * affiliate, from the profit columns on the order. Once per order —
     * `dedupe_key` rejects a second pair. A sandbox order never reaches
     * the ledger (ADR-018 decision 6). Called on delivery and on a
     * partial delivery's settlement (ADR-094 decision 35).
     */
    public function creditOrderProfit(Order $order): void
    {
        // ADR-127 decision 2: the one recognition moment. Both callers hold the order's lock.
        // ADR-152 decision 10: one timestamp for the recognition and both rows, so the
        // balance (created_at) and Reports (recognised_at) never file them in different months.
        $now = now();
        if ($order->recognised_at === null) {
            $order->forceFill(['recognised_at' => $now])->save();
        }

        if ($order->is_test) {
            return;
        }

        $this->write(LedgerOwnerType::Platform, null, $order->platform_profit, 'order_profit', 'order', $order->id, at: $now);
        $this->write(LedgerOwnerType::Affiliate, $order->affiliate_id, $order->affiliate_profit, 'order_profit', 'order', $order->id, at: $now);
    }

    /**
     * The one operation that needs real atomicity: check-then-insert must
     * be serialized per owner, or two concurrent debits can both read a
     * sufficient balance before either commits (see docs/adr.md ADR-002
     * addendum). The `ledger_accounts` row is locked as a pure mutex — it
     * holds no balance data itself. Throws InsufficientBalanceException
     * (the caller decides whether that is fatal — a withdrawal rejects it,
     * an affiliate tier-fee charge starts a grace period instead, ADR-056).
     *
     * `$type` is the ledger entry type recorded for the debit
     * ('withdrawal', 'affiliate_tier_fee', …). The stored `amount` is
     * negative.
     */
    public function debit(
        LedgerOwnerType|string $ownerType,
        ?int $ownerId,
        int $amount,
        string $type,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?int $createdBy = null,
        ?string $reason = null,
    ): LedgerEntry {
        $ownerType = LedgerOwnerType::coerce($ownerType)->value;

        return DB::transaction(function () use ($ownerType, $ownerId, $amount, $type, $referenceType, $referenceId, $createdBy, $reason) {
            LedgerAccount::query()
                ->where('owner_type', $ownerType)
                ->where('owner_id', $ownerId)
                ->lockForUpdate()
                ->firstOrFail();

            $currentBalance = $this->balance($ownerType, $ownerId);

            if ($currentBalance < $amount) {
                throw new InsufficientBalanceException(
                    "Insufficient balance for {$ownerType}#{$ownerId}: has {$currentBalance}, requested {$amount}",
                );
            }

            return $this->credit($ownerType, $ownerId, -$amount, $type, $referenceType, $referenceId, $createdBy, $reason);
        });
    }

    /**
     * A payout debit — `type = 'withdrawal'`. Thin wrapper over debit()
     * kept as the named entry point every existing caller (WithdrawalController,
     * the affiliate/platform-owner payout flow) already uses.
     */
    public function withdraw(
        LedgerOwnerType|string $ownerType,
        ?int $ownerId,
        int $amount,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?int $createdBy = null,
    ): LedgerEntry {
        return $this->debit($ownerType, $ownerId, $amount, 'withdrawal', $referenceType, $referenceId, $createdBy);
    }
}
