<?php

namespace App\Services\Sandbox;

use App\Models\LedgerAccount;
use App\Models\Reseller;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * ADR-160 decision 3: a reseller's test balance. Its own ledger account
 * (`reseller_test_wallet`), so nothing that reads the real one
 * (`reseller_wallet`) can count it. Opened on first use, with play money.
 */
final class SandboxWallet
{
    public const OPENING_BALANCE_SEN = 100_000;

    public const MAX_BALANCE_SEN = 1_000_000;

    private const ENTRY_TYPE = 'test_balance_set';

    public function __construct(private readonly LedgerService $ledger) {}

    public function balance(Reseller $reseller): int
    {
        return $this->ledger->balance(LedgerOwnerType::ResellerTestWallet, $reseller->id);
    }

    /** One reseller's, without opening it: an account not opened yet reads as what it opens with. */
    public function current(Reseller $reseller): int
    {
        return $this->balances([$reseller->id])[$reseller->id];
    }

    /**
     * For a list. A balance not opened yet reads as what it opens with.
     *
     * @param  list<int>  $resellerIds
     * @return array<int, int>
     */
    public function balances(array $resellerIds): array
    {
        $opened = LedgerAccount::query()
            ->where('owner_type', LedgerOwnerType::ResellerTestWallet->value)
            ->whereIn('owner_id', $resellerIds)
            ->pluck('owner_id')
            ->all();

        return $this->ledger->balances(LedgerOwnerType::ResellerTestWallet, $opened) + array_fill_keys($resellerIds, self::OPENING_BALANCE_SEN);
    }

    /** Idempotent: a second first use finds the account and adds nothing. */
    public function open(Reseller $reseller): void
    {
        DB::transaction(function () use ($reseller) {
            if ($this->ledger->openAccount(LedgerOwnerType::ResellerTestWallet, $reseller->id)->wasRecentlyCreated) {
                $this->ledger->credit(LedgerOwnerType::ResellerTestWallet, $reseller->id, self::OPENING_BALANCE_SEN, self::ENTRY_TYPE, reason: 'Test balance opened');
            }
        });
    }

    /** For a partner's own test order (ADR-161 decision 7): starts the balance again when it cannot pay this price. */
    public function refillFor(Reseller $reseller, int $priceSen): void
    {
        $this->open($reseller);

        if ($this->balance($reseller) < $priceSen) {
            $this->setBalance($reseller, min(max(self::OPENING_BALANCE_SEN, $priceSen), self::MAX_BALANCE_SEN), null);
        }
    }

    /** Sets the balance to an amount by writing the difference; 0 tests "not enough balance". */
    public function setBalance(Reseller $reseller, int $amountSen, ?int $adminUserId): void
    {
        if ($amountSen < 0 || $amountSen > self::MAX_BALANCE_SEN) {
            throw new InvalidArgumentException('A test balance is between 0 and '.self::MAX_BALANCE_SEN." sen; got {$amountSen}.");
        }

        $this->open($reseller);

        DB::transaction(function () use ($reseller, $amountSen, $adminUserId) {
            LedgerAccount::query()
                ->where('owner_type', LedgerOwnerType::ResellerTestWallet->value)->where('owner_id', $reseller->id)
                ->lockForUpdate()->firstOrFail();

            $difference = $amountSen - $this->balance($reseller);
            if ($difference !== 0) {
                $this->ledger->credit(LedgerOwnerType::ResellerTestWallet, $reseller->id, $difference, self::ENTRY_TYPE, createdBy: $adminUserId, reason: 'Test balance set');
            }
        });
    }
}
