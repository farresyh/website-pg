<?php

namespace App\Services\Voucher;

use App\Models\BudgetEnvelopePosting;
use App\Models\PlatformSettings;
use App\Models\Voucher;
use App\Models\VoucherRedemption;
use App\Services\Accounting\BudgetEnvelopeService;
use App\Services\Accounting\EnvelopePostingType;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Support\MalaysiaTime;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ADR-153: the one writer of a marketing voucher's cost. Issuing charges
 * its face to an envelope (decision 4); revoke, expiry and a restore after
 * expiry give the unspent part back to the envelope that was charged and
 * to the platform ledger, in one transaction, at most once per key
 * (decision 5). Per merge lineage both books always hold
 * −(Σ face − Σ returned).
 *
 * Lock order: redemption → voucher → envelopes. `BudgetEnvelopeService::post()`
 * takes the envelope lock; callers here already hold the voucher.
 */
final class MarketingVoucherCost
{
    public const LEDGER_RETURN = 'voucher_returned';

    public function __construct(
        private readonly BudgetEnvelopeService $envelopes,
        private readonly LedgerService $ledger,
    ) {}

    /** Decision 4: the face, out of the envelope the settings name now, dated the Malaysia day of issue. */
    public function charge(Voucher $voucher, ?int $by): BudgetEnvelopePosting
    {
        $envelopeId = PlatformSettings::current()->marketing_voucher_envelope_id
            ?? throw ValidationException::withMessages(['envelope' => ['Choose the envelope that pays marketing vouchers in Vouchers → Marketing voucher settings first.']]);

        return $this->envelopes->post(
            EnvelopePostingType::MarketingVoucher,
            [['budget_envelope_id' => $envelopeId, 'amount_sen' => -$voucher->amount]],
            $voucher->created_at->copy()->setTimezone(MalaysiaTime::TIMEZONE)->toDateString(),
            "Marketing voucher {$voucher->code} issued — {$voucher->reason}",
            $by,
            voucherId: $voucher->id,
            idempotencyKey: "marketing-voucher:{$voucher->id}:charge",
        );
    }

    /**
     * Decision 5: what the customer could still spend comes back. A revoke
     * (`$expiredAt` null) closes it now: call it before the revoke is saved;
     * `remaining` is exact there, since revoke() refuses an open redemption.
     * An expiry returns the balance at `expires_at`, dated that day. Nothing
     * to return writes nothing.
     */
    public function closeOut(Voucher $voucher, ?CarbonInterface $expiredAt, ?int $by): ?BudgetEnvelopePosting
    {
        if (! $voucher->isMarketing()) {
            return null;
        }

        $amount = $expiredAt === null ? $voucher->remaining : $voucher->load(['redemptions', 'mergeAsSource', 'cashRefund'])->balanceAsOf($expiredAt);

        return $amount <= 0 ? null : $this->giveBack($voucher, $amount, $expiredAt ?? now(), "marketing-voucher:{$voucher->id}:close-out", "Marketing voucher {$voucher->code}: unspent part returned", $by);
    }

    /** Decision 5: a reserved redemption given back after the voucher expired. */
    public function returnRestored(VoucherRedemption $redemption, Voucher $voucher, int $amount, ?int $by = null): ?BudgetEnvelopePosting
    {
        if (! $voucher->isMarketing() || ! $voucher->isExpired() || $amount <= 0) {
            return null;
        }

        return $this->giveBack($voucher, $amount, now(), "marketing-voucher-restore:{$redemption->id}", "Marketing voucher {$voucher->code}: restored after it expired", $by);
    }

    /**
     * Decision 6: every marketing voucher past its expiry, one per
     * transaction. Run daily and before every month close.
     *
     * ponytail: rechecks every expired, not-yet-returned marketing voucher
     * each run; a few hundred at most. Skip ones whose balance at expiry
     * was zero if that ever grows.
     *
     * @return int how many returned something
     */
    public function sweepExpired(?CarbonInterface $until = null): int
    {
        $ids = Voucher::query()->marketing()
            ->where('expires_at', '<', $until ?? now())
            ->whereNotIn('status', ['merged', 'revoked'])
            ->whereDoesntHave('envelopePostings', fn ($q) => $q->where('idempotency_key', 'like', 'marketing-voucher:%:close-out'))
            ->pluck('id');

        return $ids->filter(fn (int $id) => DB::transaction(function () use ($id) {
            $voucher = Voucher::query()->lockForUpdate()->findOrFail($id);

            return $this->closeOut($voucher, $voucher->expires_at, null) !== null;
        }))->count();
    }

    /**
     * Decision 6: the month close's check (it never sweeps inside its own
     * lock). A marketing voucher issued by the month end must be charged,
     * and one that expired by then must have given back its balance.
     */
    public function closeBlocker(int $year, int $month): ?string
    {
        $end = Carbon::create($year, $month, 1, 0, 0, 0, MalaysiaTime::TIMEZONE)->addMonthNoOverflow()->utc();

        $uncharged = Voucher::query()->marketing()
            ->where('created_at', '<', $end)
            ->whereDoesntHave('mergesAsTarget')
            ->whereDoesntHave('envelopePostings')
            ->pluck('code');
        if ($uncharged->isNotEmpty()) {
            return 'Charge the marketing voucher'.($uncharged->count() > 1 ? 's' : '').' '.$uncharged->implode(', ').' to an envelope first (php artisan app:charge-marketing-vouchers).';
        }

        $unreturned = Voucher::query()->marketing()
            ->where('expires_at', '<', $end)
            ->whereNotIn('status', ['merged', 'revoked'])
            ->whereDoesntHave('envelopePostings', fn ($q) => $q->where('idempotency_key', 'like', 'marketing-voucher:%:close-out'))
            ->with(['redemptions', 'mergeAsSource', 'cashRefund'])
            ->get()
            ->filter(fn (Voucher $v) => $v->balanceAsOf($v->expires_at) > 0)
            ->pluck('code');

        return $unreturned->isEmpty() ? null
            : 'Return the unspent part of the expired marketing voucher'.($unreturned->count() > 1 ? 's' : '').' '.$unreturned->implode(', ').' first (php artisan app:return-expired-marketing-vouchers).';
    }

    /**
     * Decision 7: an envelope can't be archived while a marketing voucher
     * charged to it can still give something back.
     */
    public function envelopeHasOpenVouchers(int $envelopeId): bool
    {
        return Voucher::query()->marketing()
            ->where(fn ($q) => $q->where('status', 'active')->orWhereHas('redemptions', fn ($r) => $r->where('status', 'reserved')))
            ->whereDoesntHave('envelopePostings', fn ($q) => $q->where('idempotency_key', 'like', 'marketing-voucher:%:close-out'))
            ->get()
            ->contains(fn (Voucher $v) => $this->chargeEnvelopeId($v) === $envelopeId);
    }

    /**
     * Decision 5: the envelope this voucher's cost sits on — its own charge,
     * or for a merge target the one envelope its sources were charged to.
     * Null if it was never charged (a voucher issued before ADR-153 until
     * `app:charge-marketing-vouchers` runs).
     */
    public function chargeEnvelopeId(Voucher $voucher): ?int
    {
        $charge = BudgetEnvelopePosting::query()->where('idempotency_key', "marketing-voucher:{$voucher->id}:charge")->with('lines')->first();
        if ($charge !== null) {
            return $charge->lines->sole()->budget_envelope_id;
        }

        $sources = $voucher->mergesAsTarget()->with('sourceVoucher')->get()->map(fn ($m) => $m->sourceVoucher);
        if ($sources->isEmpty()) {
            return null;
        }

        $ids = $sources->map(fn (Voucher $source) => $this->chargeEnvelopeId($source))->unique();

        return $ids->count() === 1 ? $ids->first() : null;
    }

    private function giveBack(Voucher $voucher, int $amount, CarbonInterface $at, string $key, string $description, ?int $by): BudgetEnvelopePosting
    {
        $envelopeId = $this->chargeEnvelopeId($voucher)
            ?? throw ValidationException::withMessages(['voucher' => ["Voucher {$voucher->code} was never charged to an envelope. Run php artisan app:charge-marketing-vouchers first."]]);

        return DB::transaction(function () use ($voucher, $amount, $at, $key, $description, $by, $envelopeId) {
            $posting = $this->envelopes->post(
                EnvelopePostingType::MarketingVoucher,
                [['budget_envelope_id' => $envelopeId, 'amount_sen' => $amount]],
                Carbon::instance($at)->setTimezone(MalaysiaTime::TIMEZONE)->toDateString(),
                $description,
                $by,
                voucherId: $voucher->id,
                idempotencyKey: $key,
            );

            if ($posting->wasRecentlyCreated) {
                $this->ledger->credit(LedgerOwnerType::Platform, null, $amount, self::LEDGER_RETURN, 'voucher', $voucher->id, $by, $description, $key);
            }

            return $posting;
        });
    }
}
