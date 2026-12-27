<?php

namespace App\Services\Voucher;

use App\Models\Voucher;
use App\Models\VoucherRedemption;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What every charged voucher has in common, whoever paid for it (ADR-153
 * decision 5, ADR-158 decision 17): its face was charged at issue, and what
 * the customer can no longer spend goes back to the payer, once per key. A
 * payer is a subclass, which says which vouchers are its own and writes its
 * own books. VoucherCosts is the door the rest of the code uses.
 *
 * Lock order: redemption → voucher → the payer's own lock. Callers here
 * already hold the voucher.
 */
abstract class VoucherCost
{
    public const LEDGER_RETURN = 'voucher_returned';

    /** Starts every idempotency key and description of this payer. */
    protected const KEY = '';

    protected const LABEL = '';

    abstract protected function pays(Voucher $voucher): bool;

    /**
     * The SQL twin of pays().
     *
     * @return Builder<Voucher>
     */
    abstract protected function vouchers(): Builder;

    /**
     * @param  Builder<Voucher>  $query
     * @return Builder<Voucher>
     */
    abstract protected function withoutCloseOut(Builder $query): Builder;

    /** Writes one return to the payer's books; the same key a second time writes nothing. */
    abstract protected function giveBack(Voucher $voucher, int $amount, CarbonInterface $at, string $key, string $description, ?int $by): void;

    /**
     * What the customer could still spend comes back. A revoke (`$expiredAt`
     * null) closes it now: call it before the revoke is saved; `remaining` is
     * exact there, since revoke() refuses an open redemption. An expiry
     * returns the balance at `expires_at`. Nothing to return writes nothing.
     *
     * @return bool whether something came back
     */
    public function closeOut(Voucher $voucher, ?CarbonInterface $expiredAt, ?int $by): bool
    {
        if (! $this->pays($voucher)) {
            return false;
        }

        $amount = $expiredAt === null ? $voucher->remaining : $voucher->load(['redemptions', 'mergeAsSource', 'cashRefund'])->balanceAsOf($expiredAt);
        if ($amount <= 0) {
            return false;
        }

        $this->giveBack($voucher, $amount, $expiredAt ?? now(), static::KEY.":{$voucher->id}:close-out", static::LABEL." {$voucher->code}: unspent part returned", $by);

        return true;
    }

    /**
     * A redemption already marked restored, given back after the voucher
     * expired. It asks the same `restored_at` as balanceAsOf(), so a restore
     * is in the close-out or here, never both and never neither.
     */
    public function returnRestored(VoucherRedemption $redemption, Voucher $voucher): void
    {
        $amount = (int) $redemption->restored_amount;
        if (! $this->pays($voucher) || $voucher->expires_at === null || $redemption->restored_at->lt($voucher->expires_at) || $amount <= 0) {
            return;
        }

        $this->giveBack($voucher, $amount, now(), static::KEY."-restore:{$redemption->id}", static::LABEL." {$voucher->code}: restored after it expired", null);
    }

    /**
     * Every one of this payer's vouchers past its expiry, one per
     * transaction. Run daily and before every month close.
     *
     * ponytail: rechecks every expired, not-yet-returned voucher each run; a
     * few hundred at most. Skip ones whose balance at expiry was zero if that
     * ever grows.
     *
     * @return int how many returned something
     */
    public function sweepExpired(): int
    {
        $ids = $this->withoutCloseOut($this->vouchers())
            ->where('expires_at', '<', now())
            ->whereNotIn('status', ['merged', 'revoked'])
            ->pluck('id');

        return $ids->filter(fn (int $id) => DB::transaction(function () use ($id) {
            $voucher = Voucher::query()->lockForUpdate()->findOrFail($id);

            return $this->closeOut($voucher, $voucher->expires_at, null);
        }))->count();
    }

    /**
     * Vouchers that can still give something back to their payer.
     *
     * @return Builder<Voucher>
     */
    protected function open(): Builder
    {
        return $this->withoutCloseOut($this->vouchers())
            ->where(fn (Builder $q) => $q->where('status', 'active')->orWhereHas('redemptions', fn (Builder $r) => $r->where('status', 'reserved')));
    }
}
