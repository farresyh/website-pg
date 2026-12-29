<?php

namespace App\Services\Reseller;

use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\PartnerApplication;
use App\Models\Reseller;
use App\Models\ResellerApiKey;
use App\Models\ResellerRebateMilestone;
use App\Models\ResellerWebhook;
use App\Models\WalletTopupAttempt;
use App\Models\WhatsAppGroup;
use App\Services\Accounting\AccountingPeriod;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Services\PartnerApplication\PartnerApplicationStatus;
use App\Services\Rebate\UnspentRebate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * ADR-131 decisions 12-16: the ONE way a Reseller is removed.
 *
 * The admin sends the refund first (a bank transfer to the account the money
 * came from, outside the system), then calls `close()`, which in one
 * transaction: locks the wallet account, refuses while a claim is open,
 * debits the whole balance (`wallet_closure_refund`), deactivates and
 * soft-deletes the reseller, and revokes every key, login, group and
 * webhook. A closed account is never credited again: the settlement seam
 * (`OrderSettlementService::settle()`) refuses it.
 *
 * The debit is dated today, so the transfer date must be a day of this
 * Kuala Lumpur month: a transfer in one month and a debit in the next
 * would show a false surplus in the first month's cash equation.
 * `ponytail:` a refund sent on the last day of a month cannot be closed in the
 * next: close it before midnight. Add a dated ledger write if that ever bites.
 */
final class ResellerClosureService
{
    public const CLOSE_UNPAID_AFTER_DAYS = 30;

    public function __construct(
        private readonly LedgerService $ledger,
        private readonly UnspentRebate $unspentRebate,
        private readonly ResellerAccountStatus $accountStatus,
    ) {}

    /**
     * ADR-139 decision 15: what a closure refunds. Unspent rebate credit is
     * forfeited, so only the rest of the balance goes back to the payer.
     *
     * @return array{balance_sen: int, unspent_rebate_sen: int, refund_sen: int}
     */
    public function refundable(Reseller $reseller): array
    {
        $balance = $this->ledger->balance(LedgerOwnerType::ResellerWallet, $reseller->id);
        $unspent = min(max(0, $balance), $this->unspentRebate->forReseller($reseller->id));

        return ['balance_sen' => $balance, 'unspent_rebate_sen' => $unspent, 'refund_sen' => $balance - $unspent];
    }

    /**
     * What still stands between this reseller and a closure, as sentences.
     *
     * @return list<string>
     */
    public function blockers(Reseller $reseller): array
    {
        $blockers = [];

        // Not closed = not delivered and not already compensated: still with the supplier,
        // or Failed / PartiallyDelivered with no refund yet (the reseller is still owed it).
        $open = Order::query()->real()->where('wallet_reseller_id', $reseller->id)->whereNot(fn ($q) => $q->closed())->count();
        if ($open > 0) {
            $blockers[] = "{$open} order(s) are not finished. Wait for delivery, or refund a failed order to the balance first.";
        }

        // Any pending attempt, whatever its expires_at: a payment made just before expiry can still
        // reach us late and would credit a closed account.
        $pending = WalletTopupAttempt::query()
            ->where('reseller_id', $reseller->id)
            ->where('status', WalletTopupAttemptStatus::Pending->value)
            ->count();
        if ($pending > 0) {
            $blockers[] = "{$pending} Add Balance payment(s) are still pending. Wait until they are paid, failed or expired.";
        }

        return $blockers;
    }

    /** The refunded amount (0 for an empty balance). */
    public function close(Reseller $reseller, int $adminUserId, string $transferredOn, ?string $bankReference): int
    {
        $refunded = DB::transaction(function () use ($reseller, $adminUserId, $transferredOn, $bankReference) {
            AccountingPeriod::assertTransferDate($transferredOn, 'transferred_on', 'The transfer date must be a day this month, not in the future. Close the account on the day you send the refund.');
            // The mutex first: an order or a payment either commits before this and is then seen
            // below, or waits and finds an empty balance.
            $locked = $this->lock($reseller);
            if ($locked === null) {
                throw ValidationException::withMessages(['reseller' => ['This account is already closed.']]);
            }

            $blockers = $this->blockers($locked);
            if ($blockers !== []) {
                throw ValidationException::withMessages(['reseller' => $blockers]);
            }

            ['unspent_rebate_sen' => $unspent, 'refund_sen' => $refund] = $this->refundable($locked);
            if ($refund > 0 && blank($bankReference)) {
                throw ValidationException::withMessages(['bank_reference' => ['Enter the bank reference of the refund you sent.']]);
            }
            if ($unspent > 0) {
                $this->ledger->debit(
                    LedgerOwnerType::ResellerWallet,
                    $locked->id,
                    $unspent,
                    WalletEntryType::RebateForfeit->value,
                    'reseller',
                    $locked->id,
                    $adminUserId,
                    'Account closed. Unspent rebate credit forfeited (ADR-139 decision 15).',
                );
            }
            // An unclaimed reward lapses with the account: a reversal of the revenue reduction, dated now.
            ResellerRebateMilestone::query()->where('reseller_id', $locked->id)->where('state', ResellerRebateMilestone::AVAILABLE)
                ->update(['state' => ResellerRebateMilestone::EXPIRED, 'expired_at' => now()]);

            if ($refund > 0) {
                $this->ledger->debit(
                    LedgerOwnerType::ResellerWallet,
                    $locked->id,
                    $refund,
                    WalletEntryType::ClosureRefund->value,
                    'reseller',
                    $locked->id,
                    $adminUserId,
                    'Account closed. Refund sent '.$transferredOn.', bank ref '.$bankReference.'.',
                );
            }

            $this->retire($locked, $adminUserId);

            return $refund;
        });

        Log::info('Reseller account closed', [
            'reseller_id' => $reseller->id,
            'refunded_sen' => $refunded,
            'transferred_on' => $transferredOn,
            'admin_user_id' => $adminUserId,
        ]);

        return $refunded;
    }

    /**
     * ADR-133 2026-12-23 addendum, decision 10: a self-serve account that never paid, deactivated
     * for {@see CLOSE_UNPAID_AFTER_DAYS} days, is closed with nothing to refund. Re-checked under
     * the wallet lock, so a payment that lands meanwhile wins. False when it no longer qualifies.
     */
    public function closeNeverFunded(Reseller $reseller): bool
    {
        $closed = DB::transaction(function () use ($reseller) {
            $locked = $this->lock($reseller);
            $qualifies = $locked !== null
                && ! $locked->is_active
                && $locked->deactivated_at !== null
                && $locked->deactivated_at->lte(now()->subDays(self::CLOSE_UNPAID_AFTER_DAYS))
                && Reseller::query()->whereKey($locked->id)->onboarding()->exists()
                && $this->blockers($locked) === []
                && $this->ledger->balance(LedgerOwnerType::ResellerWallet, $locked->id) === 0
                && ! LedgerEntry::query()->where('owner_type', LedgerOwnerType::ResellerWallet->value)->where('owner_id', $locked->id)->exists();
            if (! $qualifies) {
                return false;
            }

            $this->retire($locked, null);

            return true;
        });

        if ($closed) {
            Log::info('Unpaid self-serve reseller closed', ['reseller_id' => $reseller->id]);
        }

        return $closed;
    }

    /** The mutex first: an order or a payment either commits before this and is then seen, or waits. */
    private function lock(Reseller $reseller): ?Reseller
    {
        LedgerAccount::query()
            ->where('owner_type', LedgerOwnerType::ResellerWallet->value)
            ->where('owner_id', $reseller->id)
            ->lockForUpdate()
            ->firstOrFail();

        return Reseller::query()->lockForUpdate()->find($reseller->id);
    }

    /** Revoke every way in, deactivate and soft-delete; an unpaid self-serve application is closed too. */
    private function retire(Reseller $locked, ?int $adminUserId): void
    {
        ResellerApiKey::query()->where('reseller_id', $locked->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
        foreach ($locked->users()->get() as $user) {
            $user->tokens()->delete();
            $user->update(['is_active' => false]);
        }
        WhatsAppGroup::query()->where('owner_type', WhatsAppGroup::OWNER_RESELLER)->where('owner_id', $locked->id)->update(['is_active' => false]);
        ResellerWebhook::query()->where('reseller_id', $locked->id)->update(['is_active' => false]);

        // An account closed before its first payment: its sign-in and link stop working, its email may
        // apply again, and the declined-data prune deletes the documents 90 days on.
        PartnerApplication::query()->where('reseller_id', $locked->id)->where('status', PartnerApplicationStatus::AwaitingPayment)
            ->update([
                'status' => PartnerApplicationStatus::Declined->value, 'active_email' => null, 'password' => null,
                'token_hash' => null, 'token_expires_at' => null, 'decided_at' => now(), 'decided_by_admin_id' => $adminUserId,
            ]);

        $this->accountStatus->deactivate($locked, ResellerDeactivationReason::Closed, $adminUserId);
        $locked->delete();
    }
}
