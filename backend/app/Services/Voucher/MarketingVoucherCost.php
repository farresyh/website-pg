<?php

namespace App\Services\Voucher;

use App\Models\BudgetEnvelopePosting;
use App\Models\PlatformSettings;
use App\Models\Voucher;
use App\Services\Accounting\BudgetEnvelopeService;
use App\Services\Accounting\EnvelopePostingType;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Support\MalaysiaTime;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ADR-153: the one writer of a marketing voucher's cost. Issuing charges
 * its face to an envelope (decision 4); revoke, expiry and a restore after
 * expiry give the unspent part back (VoucherCost) to the envelope that was
 * charged and to the platform ledger, in one transaction, at most once per
 * key (decision 5). Per merge lineage both books always hold
 * −(Σ face − Σ returned).
 *
 * Lock order: redemption → voucher → envelopes. `BudgetEnvelopeService::post()`
 * takes the envelope lock; callers here already hold the voucher.
 */
final class MarketingVoucherCost extends VoucherCost
{
    protected const KEY = 'marketing-voucher';

    protected const LABEL = 'Marketing voucher';

    private const CLOSE_OUT_KEYS = self::KEY.':%:close-out';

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
            idempotencyKey: self::KEY.":{$voucher->id}:charge",
        );
    }

    /**
     * Decision 6: the month close's check (it never sweeps inside its own
     * lock). A marketing voucher issued by the month end must be charged,
     * and one that expired by then must have given back its balance.
     */
    public function closeBlocker(int $year, int $month): ?string
    {
        $end = Carbon::create($year, $month, 1, 0, 0, 0, MalaysiaTime::TIMEZONE)->addMonthNoOverflow()->utc();

        if (($uncharged = $this->unchargedBefore($end)) !== null) {
            return $uncharged;
        }

        $unreturned = $this->withoutCloseOut($this->vouchers())
            ->where('expires_at', '<', $end)
            ->whereNotIn('status', ['merged', 'revoked'])
            ->with(['redemptions', 'mergeAsSource', 'cashRefund'])
            ->get()
            ->filter(fn (Voucher $v) => $v->balanceAsOf($v->expires_at) > 0)
            ->pluck('code');

        return $unreturned->isEmpty() ? null
            : 'Return the unspent part of the expired marketing voucher'.($unreturned->count() > 1 ? 's' : '').' '.$unreturned->implode(', ').' first (php artisan app:return-expired-vouchers).';
    }

    /** Why the marketing vouchers issued before `$end` can't be settled in the books, or null. Reads only. */
    public function unchargedBefore(Carbon $end): ?string
    {
        $uncharged = Voucher::query()->marketing()
            ->where('created_at', '<', $end)
            ->whereDoesntHave('mergesAsTarget')
            ->whereDoesntHave('envelopePostings')
            ->pluck('code');

        return $uncharged->isEmpty() ? null
            : 'Charge the marketing voucher'.($uncharged->count() > 1 ? 's' : '').' '.$uncharged->implode(', ').' to an envelope first (php artisan app:charge-marketing-vouchers).';
    }

    /**
     * Decision 7: an envelope can't be archived while a marketing voucher
     * charged to it can still give something back.
     */
    public function envelopeHasOpenVouchers(int $envelopeId): bool
    {
        return $this->open()->get()->contains(fn (Voucher $v) => $this->chargeEnvelopeId($v) === $envelopeId);
    }

    /**
     * Decision 5: the envelope this voucher's cost sits on — its own charge,
     * or for a merge target the one envelope its sources were charged to.
     * Null if it was never charged (a voucher issued before ADR-153 until
     * `app:charge-marketing-vouchers` runs).
     */
    public function chargeEnvelopeId(Voucher $voucher): ?int
    {
        $charge = BudgetEnvelopePosting::query()->where('idempotency_key', self::KEY.":{$voucher->id}:charge")->with('lines')->first();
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

    protected function pays(Voucher $voucher): bool
    {
        return $voucher->isMarketing();
    }

    protected function vouchers(): Builder
    {
        return Voucher::query()->marketing();
    }

    protected function withoutCloseOut(Builder $query): Builder
    {
        return $query->whereDoesntHave('envelopePostings', fn (Builder $q) => $q->where('idempotency_key', 'like', self::CLOSE_OUT_KEYS));
    }

    protected function giveBack(Voucher $voucher, int $amount, CarbonInterface $at, string $key, string $description, ?int $by): void
    {
        $envelopeId = $this->chargeEnvelopeId($voucher)
            ?? throw ValidationException::withMessages(['voucher' => ["Voucher {$voucher->code} was never charged to an envelope. Run php artisan app:charge-marketing-vouchers first."]]);

        DB::transaction(function () use ($voucher, $amount, $at, $key, $description, $by, $envelopeId) {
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
        });
    }
}
