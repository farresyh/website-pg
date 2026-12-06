<?php

namespace App\Services\Clipper;

use App\Jobs\SendClipperEmailJob;
use App\Models\Clip;
use App\Models\Clipper;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\PlatformSettings;
use App\Models\Withdrawal;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Services\Withdrawal\WithdrawalStatus;
use App\Support\MalaysiaTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * ADR-148 decision 38, S13, W1, W2, W5: the monthly clipper payout. The platform opens one
 * ticket per clipper per Malaysia month from the 1st (the ADR-132 shape; a separate service
 * because the affiliate one is built around a tier-fee reserve, T5).
 *
 * `amounts()` is the one computation: the opener, the worklist, the clipper's page and the
 * re-plan at approve (S14) all read it. R is the net clip credits of the clipper's clips whose
 * review is open now (W1); the payout is `max(0, min(B_cutoff − R_cutoff, B_now − R_now))`, so a
 * reversal, a new review or a later debit can never make a ticket bigger than what is there.
 *
 * Concurrency: the plan and the create run in one transaction holding the clipper's
 * `ledger_accounts` row, as its first statement (the REPEATABLE READ gotcha of 2026-11-16).
 * Clawbacks take the same lock; credits take none (S10) and only add. The unique
 * `(owner_type, owner_id, payout_period)` index is the backstop.
 */
final class ClipperPayoutService
{
    /** The admin transfers within the 1st to 7th; a Pending ticket past it is stale. */
    public const PAYOUT_WINDOW_DAYS = 7;

    public function __construct(private readonly LedgerService $ledger) {}

    /** The 1st 00:00 MYT that starts a payout period ("Y-m"). */
    public static function cutoff(string $period): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m', $period, MalaysiaTime::TIMEZONE);
    }

    /**
     * @return array{balance_cutoff: int, balance_now: int, reserve_cutoff: int, reserve_now: int, amount: int}
     */
    public function amounts(int $clipperId, CarbonImmutable $cutoff): array
    {
        $balance_cutoff = $this->ledger->balance(LedgerOwnerType::Clipper, $clipperId, $cutoff);
        $balance_now = $this->ledger->balance(LedgerOwnerType::Clipper, $clipperId);
        $reserve_cutoff = $this->reserve($clipperId, $cutoff);
        $reserve_now = $this->reserve($clipperId);
        $amount = max(0, min($balance_cutoff - $reserve_cutoff, $balance_now - $reserve_now));

        return compact('balance_cutoff', 'balance_now', 'reserve_cutoff', 'reserve_now', 'amount');
    }

    /**
     * W2: the minimum and the TT fee follow the bank's country.
     *
     * @return array{min: int, transfer_fee: int}
     */
    public static function terms(?string $bankCountry): array
    {
        $settings = PlatformSettings::current();

        return $bankCountry === null || $bankCountry === 'MY'
            ? ['min' => $settings->clip_payout_min_my_sen, 'transfer_fee' => 0]
            : ['min' => $settings->clip_payout_min_foreign_sen, 'transfer_fee' => $settings->clip_tt_fee_sen];
    }

    /**
     * @return array{period: string, balance_cutoff: int, balance_now: int, reserve_cutoff: int, reserve_now: int, amount: int, min: int, transfer_fee: int, skip: ?string}
     *
     * `skip` is null when a ticket would open, else `already_opened`, `open_ticket` (an
     * undebited Pending ticket), `suspended` (W5), `no_bank` or `below_min`.
     */
    public function plan(Clipper $clipper, ?CarbonImmutable $now = null): array
    {
        $period = ($now ?? CarbonImmutable::now())->setTimezone(MalaysiaTime::TIMEZONE)->format('Y-m');
        $amounts = $this->amounts($clipper->id, self::cutoff($period));
        $terms = self::terms($clipper->bank_country);

        $owned = Withdrawal::query()->where('owner_type', LedgerOwnerType::Clipper->value)->where('owner_id', $clipper->id);
        $skip = match (true) {
            (clone $owned)->where('payout_period', $period)->exists() => 'already_opened',
            (clone $owned)->where('status', WithdrawalStatus::Pending->value)->exists() => 'open_ticket',
            // W5: suspension withholds; a closed account is still paid its balance (Terms §9).
            $clipper->status === ClipperStatus::Suspended => 'suspended',
            ! $clipper->hasBankDetails() => 'no_bank',
            $amounts['amount'] < $terms['min'] => 'below_min',
            default => null,
        };

        return ['period' => $period, ...$amounts, ...$terms, 'skip' => $skip];
    }

    public function openMonthly(Clipper $clipper, ?CarbonImmutable $now = null): ?Withdrawal
    {
        // A balance can exist with no ledger_accounts row; openAccount() is idempotent.
        $this->ledger->openAccount(LedgerOwnerType::Clipper, $clipper->id);

        $ticket = DB::transaction(function () use ($clipper, $now) {
            LedgerAccount::query()->where('owner_type', LedgerOwnerType::Clipper->value)->where('owner_id', $clipper->id)->lockForUpdate()->firstOrFail();
            $clipper = Clipper::query()->findOrFail($clipper->id);

            $plan = $this->plan($clipper, $now);
            if ($plan['skip'] !== null) {
                return null;
            }

            return Withdrawal::query()->create([
                'owner_type' => LedgerOwnerType::Clipper->value,
                'owner_id' => $clipper->id,
                'payout_period' => $plan['period'],
                'amount' => $plan['amount'],
                'transfer_fee_sen' => $plan['transfer_fee'],
                'bank_name' => $clipper->bank_name,
                'bank_account_no' => $clipper->bank_account_no,
                'bank_account_holder' => $clipper->bank_account_holder,
                'payee_legal_name' => $clipper->legal_name,
                'bank_country' => $clipper->bank_country,
                'swift_bic' => $clipper->swift_bic,
                'status' => WithdrawalStatus::Pending,
                'requested_by' => null,
                'affiliate_user_id' => null,
            ]);
        });

        if ($ticket !== null) {
            SendClipperEmailJob::dispatch($clipper->id, ClipperMailCopy::money($clipper->language, 'opened', $ticket->amount, $ticket->transfer_fee_sen), '/payouts');
        }

        return $ticket;
    }

    /**
     * One clipper failing must not stop the run. Only clippers with any ledger row are looked at.
     *
     * @return array{opened: int, failed: int}
     */
    public function openAll(?CarbonImmutable $now = null): array
    {
        $opened = 0;
        $failed = 0;

        $this->withLedger()->each(function (Clipper $clipper) use ($now, &$opened, &$failed) {
            try {
                $this->openMonthly($clipper, $now) !== null && $opened++;
            } catch (\Throwable $e) {
                $failed++;
                Log::error('Clipper payout failed to open', ['clipper_id' => $clipper->id, 'error' => $e->getMessage()]);
            }
        });

        return compact('opened', 'failed');
    }

    /**
     * ADR-132 decision 10, W12: clippers with money who got no ticket and why, one row each,
     * except below the minimum, which is one count and total (there may be many); and Pending
     * tickets left past the window.
     *
     * @return array{period: string, skipped: list<array<string, mixed>>, below_min: array{count: int, balance: int, held_for_review: int}, stale_tickets: list<array<string, mixed>>}
     */
    public function worklist(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $month = $now->setTimezone(MalaysiaTime::TIMEZONE)->startOfMonth();
        $period = $month->format('Y-m');

        $skipped = [];
        $belowMin = ['count' => 0, 'balance' => 0, 'held_for_review' => 0];
        $this->withLedger()->orderBy('id')->each(function (Clipper $clipper) use ($now, &$skipped, &$belowMin) {
            $plan = $this->plan($clipper, $now);
            if ($plan['balance_now'] <= 0 || ! in_array($plan['skip'], ['no_bank', 'below_min', 'open_ticket', 'suspended'], true)) {
                return;
            }
            if ($plan['skip'] === 'below_min') {
                $belowMin['count']++;
                $belowMin['balance'] += $plan['balance_now'];
                $belowMin['held_for_review'] += $plan['reserve_now'];

                return;
            }
            $skipped[] = [
                'clipper_id' => $clipper->id,
                'name' => $clipper->display_name,
                'balance' => $plan['balance_now'],
                'held_for_review' => $plan['reserve_now'],
                'amount' => $plan['amount'],
                'skip' => $plan['skip'],
            ];
        });

        $windowEnd = $month->addDays(self::PAYOUT_WINDOW_DAYS);
        $stale = Withdrawal::query()
            ->where('owner_type', LedgerOwnerType::Clipper->value)
            ->where('status', WithdrawalStatus::Pending->value)
            ->where(fn ($q) => $q->where('payout_period', '<', $period)
                ->when($now->gt($windowEnd), fn ($q) => $q->orWhere('payout_period', $period)))
            ->orderBy('id')
            ->get(['id', 'owner_id', 'amount', 'payout_period']);
        $names = Clipper::query()->whereIn('id', $stale->pluck('owner_id'))->pluck('display_name', 'id');

        return [
            'period' => $period,
            'skipped' => $skipped,
            'below_min' => $belowMin,
            'stale_tickets' => $stale->map(fn (Withdrawal $w) => ['id' => $w->id, 'clipper_id' => $w->owner_id, 'name' => $names[$w->owner_id] ?? null, 'amount' => $w->amount, 'payout_period' => $w->payout_period])->all(),
        ];
    }

    /** W1: net clip credits of this clipper's clips awaiting review now, optionally only rows before `$before`. */
    private function reserve(int $clipperId, ?CarbonImmutable $before = null): int
    {
        return (int) LedgerEntry::query()
            ->where('owner_type', LedgerOwnerType::Clipper->value)
            ->where('owner_id', $clipperId)
            ->where('reference_type', 'clip')
            ->whereIn('reference_id', Clip::query()->select('id')->where('clipper_id', $clipperId)->whereNotNull('open_review_id'))
            ->when($before !== null, fn ($q) => $q->where('created_at', '<', $before->utc()))
            ->sum('amount');
    }

    /** @return \Illuminate\Database\Eloquent\Builder<Clipper> */
    private function withLedger()
    {
        return Clipper::query()->whereIn('id', LedgerEntry::query()->select('owner_id')->where('owner_type', LedgerOwnerType::Clipper->value));
    }
}
