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

        $earlier = $this->orderProfitNets($order);
        if ($earlier === []) {
            $this->write(LedgerOwnerType::Platform, null, $order->platform_profit, 'order_profit', 'order', $order->id, at: $now);
            $this->write(LedgerOwnerType::Affiliate, $order->affiliate_id, $order->affiliate_profit, 'order_profit', 'order', $order->id, at: $now);

            return;
        }

        // ADR-102 2026-12-01 addendum: delivered again after a late-failure
        // reopen reversed the first credit. Only a net of zero may be credited
        // again, as a reasoned row (the first one holds the `dedupe_key`);
        // anything else is the double credit the backstop exists to stop.
        if (array_filter($earlier) !== []) {
            throw new \LogicException("Order #{$order->id} already holds order profit; it is credited again only after a reopen reversed it.");
        }

        $reason = "Order {$order->order_number} delivered again after a reopen";
        foreach ([[LedgerOwnerType::Platform, null, $order->platform_profit], [LedgerOwnerType::Affiliate, $order->affiliate_id, $order->affiliate_profit]] as [$owner, $ownerId, $amount]) {
            if ($amount !== 0) {
                $this->write($owner, $ownerId, $amount, 'order_profit', 'order', $order->id, reason: $reason, at: $now);
            }
        }
    }

    /**
     * ADR-102 2026-12-01 addendum (PRD §16 item 211): a delivered order the
     * supplier failed late gives back what it earned. Negates each owner's net
     * `order_profit` (corrections included, so what was credited, not the
     * order's profit columns that ADR-105/111 may since have moved); an owner
     * at zero gets no row. The reason is shown on the affiliate's Commission
     * Statement, so it names no supplier and no cost. Caller holds the order lock.
     */
    public function reverseOrderProfit(Order $order): void
    {
        if ($order->is_test) {
            return;
        }

        $now = now();
        foreach ($this->orderProfitNets($order) as $owner => $net) {
            if ($net === 0) {
                continue;
            }
            [$ownerType, $ownerId] = explode(':', $owner);
            $this->write($ownerType, $ownerId === '' ? null : (int) $ownerId, -$net, 'order_profit', 'order', $order->id,
                reason: "Order {$order->order_number} reopened: the delivery failed after it was confirmed", at: $now);
        }
    }

    /** @return array<string, int> "owner_type:owner_id" => net sen, empty when nothing was ever credited */
    private function orderProfitNets(Order $order): array
    {
        return LedgerEntry::query()
            ->where('type', 'order_profit')
            ->where('reference_type', 'order')
            ->where('reference_id', $order->id)
            ->selectRaw('owner_type, owner_id, SUM(amount) as net')
            ->groupBy('owner_type', 'owner_id')
            ->get()
            ->mapWithKeys(fn ($row) => ["{$row->owner_type}:{$row->owner_id}" => (int) $row->net])
            ->all();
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
     * ADR-148 T1: a reversal that may take the balance below zero (a clip reversed after its
     * credits were paid out is clawed back from future earnings, decision 37). It takes the
     * owner's account lock like debit(), so it serialises with a payout reading the balance,
     * but has no "insufficient" check. `$amount` is positive; the stored row is negative.
     */
    public function clawback(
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
            LedgerAccount::query()->where('owner_type', $ownerType)->where('owner_id', $ownerId)->lockForUpdate()->firstOrFail();

            return $this->write($ownerType, $ownerId, -$amount, $type, $referenceType, $referenceId, $createdBy, $reason);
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
