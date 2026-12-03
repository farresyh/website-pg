<?php

namespace App\Services\Withdrawal;

use App\Models\Affiliate;
use App\Models\Clipper;
use App\Models\Withdrawal;
use App\Services\Ledger\LedgerOwnerType;
use Illuminate\Support\Collection;

/**
 * ADR-148 T18, S22, W4: the admin's view of payout tickets, whoever is paid. One shape for the
 * PekanGame Withdrawals page (affiliates) and the PekanClip Payouts page (clippers):
 * - `owner {type, id, name}`;
 * - `bank_details_changed_since_last_approval` against the same owner's last approved or
 *   completed ticket (keyed by type and id, so affiliate #5 is never compared with clipper #5);
 * - for a clipper: `sent_sen` (gross − TT fee), `first_payout`, and `name_mismatch` when the
 *   account holder's name differs from the legal name given with the bank details (W4; banks
 *   shorten long names, so it is a flag for the admin, never a block).
 */
final class WithdrawalPresenter
{
    /**
     * @param  Collection<int, Withdrawal>  $withdrawals
     * @return Collection<int, array<string, mixed>>
     */
    public static function rows(Collection $withdrawals): Collection
    {
        $names = [
            LedgerOwnerType::Affiliate->value => Affiliate::withTrashed()->whereIn('id', $withdrawals->where('owner_type', LedgerOwnerType::Affiliate->value)->pluck('owner_id')->unique())->pluck('business_name', 'id'),
            LedgerOwnerType::Clipper->value => Clipper::query()->whereIn('id', $withdrawals->where('owner_type', LedgerOwnerType::Clipper->value)->pluck('owner_id')->unique())->pluck('display_name', 'id'),
        ];

        $paid = Withdrawal::query()
            ->whereIn('status', [WithdrawalStatus::Approved->value, WithdrawalStatus::Completed->value])
            ->where(fn ($q) => $withdrawals->groupBy('owner_type')->each(fn ($rows, $type) => $q->orWhere(fn ($q) => $q->where('owner_type', $type)->whereIn('owner_id', $rows->pluck('owner_id')->unique()))))
            ->orderBy('id')
            ->get()
            ->groupBy(fn (Withdrawal $w) => "{$w->owner_type}:{$w->owner_id}");

        return $withdrawals->map(function (Withdrawal $w) use ($names, $paid) {
            $earlier = ($paid->get("{$w->owner_type}:{$w->owner_id}") ?? collect())->filter(fn (Withdrawal $p) => $p->id < $w->id);
            $isClipper = $w->owner_type === LedgerOwnerType::Clipper->value;

            return [
                ...$w->toArray(),
                'owner' => ['type' => $w->owner_type, 'id' => $w->owner_id, 'name' => $names[$w->owner_type][$w->owner_id] ?? null],
                'bank_details_changed_since_last_approval' => self::bankChanged($w, $earlier->last()),
                'sent_sen' => $w->amount - $w->transfer_fee_sen,
                'first_payout' => $isClipper ? $earlier->isEmpty() : null,
                'name_mismatch' => $isClipper && $w->payee_legal_name !== null ? self::normalise($w->payee_legal_name) !== self::normalise($w->bank_account_holder) : null,
            ];
        });
    }

    /** Null when there is no earlier approved ticket to compare with (a first payout). */
    private static function bankChanged(Withdrawal $w, ?Withdrawal $last): ?bool
    {
        if ($last === null) {
            return null;
        }

        foreach (['bank_name', 'bank_account_no', 'bank_account_holder', 'bank_country', 'swift_bic'] as $field) {
            if ($last->{$field} !== $w->{$field}) {
                return true;
            }
        }

        return false;
    }

    private static function normalise(string $name): string
    {
        return trim(preg_replace('/\s+/', ' ', preg_replace('/[^\p{L}\p{N}\s]/u', '', mb_strtoupper($name))));
    }
}
