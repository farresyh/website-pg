<?php

namespace App\Services\Voucher;

use App\Models\LedgerEntry;
use App\Models\Voucher;
use App\Services\Affiliate\AffiliateFunds;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * ADR-158 decisions 16, 17 and 20: a voucher an affiliate pays for. Its face
 * leaves the affiliate's balance at issue and the unspent part comes back
 * there. Only the affiliate's ledger moves: no platform row, no envelope, no
 * profit. The customer's claim lasts until the close-out row is written
 * (Voucher::scopeOutstandingAt()), so the month close needs no check of it.
 */
final class AffiliateVoucherCost extends VoucherCost
{
    public const LEDGER_ISSUE = 'voucher_issued';

    protected const KEY = 'affiliate-voucher';

    protected const LABEL = 'Voucher';

    /** The idempotency keys of the rows that close a voucher out, for Voucher::affiliateCloseOut(). */
    public const CLOSE_OUT_KEYS = self::KEY.':%:close-out';

    public function __construct(
        private readonly AffiliateFunds $funds,
        private readonly LedgerService $ledger,
    ) {}

    /** Decision 26: the first statement of the issue's transaction, held to its end. */
    public function lock(int $affiliateId): void
    {
        $this->funds->lock($affiliateId);
    }

    /** Refuses a face above what the affiliate has free. The caller holds lock(). */
    public function assertCanPay(int $affiliateId, int $amountSen): void
    {
        AffiliateFunds::refuseAbove($amountSen, $this->funds->availableSen($affiliateId), 'amount');
    }

    public function charge(Voucher $voucher, ?int $by): void
    {
        // The affiliate reads this row, so it carries no admin's reason and no customer.
        $this->ledger->credit(LedgerOwnerType::Affiliate, $voucher->charged_affiliate_id, -$voucher->amount, self::LEDGER_ISSUE, 'voucher', $voucher->id, $by,
            self::LABEL." {$voucher->code} issued to a customer", self::KEY.":{$voucher->id}:charge");
    }

    /** An affiliate can't be deleted while a voucher it paid for can still give something back. */
    public function affiliateHasOpenVouchers(int $affiliateId): bool
    {
        return $this->open()->where('charged_affiliate_id', $affiliateId)->exists();
    }

    /**
     * The issue and return rows of every affiliate's vouchers: a claim that
     * moved between an affiliate and a customer, never cash (decision 29).
     *
     * @return Collection<int, LedgerEntry>
     */
    public static function entriesBetween(?CarbonInterface $from, ?CarbonInterface $toExclusive): Collection
    {
        return LedgerEntry::query()
            ->where('owner_type', LedgerOwnerType::Affiliate->value)
            ->whereIn('type', [self::LEDGER_ISSUE, self::LEDGER_RETURN])
            ->when($from, fn (Builder $q) => $q->where('created_at', '>=', $from))
            ->when($toExclusive, fn (Builder $q) => $q->where('created_at', '<', $toExclusive))
            ->orderBy('id')
            ->get();
    }

    protected function pays(Voucher $voucher): bool
    {
        return $voucher->isAffiliatePaid();
    }

    protected function vouchers(): Builder
    {
        return Voucher::query()->affiliatePaid();
    }

    protected function withoutCloseOut(Builder $query): Builder
    {
        return $query->whereDoesntHave('affiliateCloseOut');
    }

    protected function giveBack(Voucher $voucher, int $amount, CarbonInterface $at, string $key, string $description, ?int $by): void
    {
        // The caller holds the voucher, so the row this could repeat is already visible.
        if (LedgerEntry::query()->where('idempotency_key', $key)->exists()) {
            return;
        }

        // Dated now, not `$at`: a ledger row is never backdated.
        $this->ledger->credit(LedgerOwnerType::Affiliate, $voucher->charged_affiliate_id, $amount, self::LEDGER_RETURN, 'voucher', $voucher->id, $by, $description, $key);
    }
}
