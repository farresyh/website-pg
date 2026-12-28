<?php

namespace App\Services\Reseller;

use App\Models\LedgerEntry;
use App\Models\Reseller;
use App\Models\WalletTopupAttempt;
use App\Services\Ledger\LedgerOwnerType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * ADR-073 2026-12-28 addendum: how often and how much resellers add to their
 * Purchase Balance, and how long it lasts. Read from the ledger on every
 * call; nothing is stored, so it cannot disagree with the balance. A manual
 * credit is a top-up (same ledger type); a refund or a rebate is not.
 */
final class ResellerTopupInsights
{
    private const WINDOW_DAYS = 30;

    /** The order pace is read over this many days, or since the first order in them. */
    private const PACE_DAYS = 14;

    /** Fewer orders, or a shorter history, is no pace to plan on. */
    private const PACE_MIN_ORDERS = 5;

    private const PACE_MIN_HOURS = 48;

    /**
     * @param  array<int, int>  $balances  sen, keyed by reseller id
     * @return array<int, array{last_at: ?string, last_sen: ?int, window_sen: int, window_count: int, not_paid_count: int, days_left: ?int}>
     */
    public function forResellers(array $balances): array
    {
        if ($balances === []) {
            return [];
        }

        $ids = array_keys($balances);
        $now = CarbonImmutable::now();
        $since = $now->subDays(self::WINDOW_DAYS);

        $lastIds = $this->topups()->whereIn('owner_id', $ids)->groupBy('owner_id')->selectRaw('MAX(id)');
        $last = LedgerEntry::query()->whereIn('id', $lastIds)->get(['owner_id', 'amount', 'created_at'])->keyBy('owner_id');
        $window = $this->topups()->whereIn('owner_id', $ids)->where('created_at', '>=', $since)
            ->groupBy('owner_id')->selectRaw('owner_id, SUM(amount) as total, COUNT(*) as times')->get()->keyBy('owner_id');
        $notPaid = WalletTopupAttempt::query()->whereIn('reseller_id', $ids)->where('created_at', '>=', $since)
            ->whereIn('status', [WalletTopupAttemptStatus::Failed, WalletTopupAttemptStatus::Expired])
            ->groupBy('reseller_id')->selectRaw('reseller_id, COUNT(*) as times')->pluck('times', 'reseller_id');
        $pace = $this->pacePerDay($ids, $now);

        $out = [];
        foreach ($balances as $id => $balance) {
            $out[$id] = [
                'last_at' => $last->get($id)?->created_at->toIso8601String(),
                'last_sen' => $last->has($id) ? (int) $last[$id]->amount : null,
                'window_sen' => (int) ($window->get($id)->total ?? 0),
                'window_count' => (int) ($window->get($id)->times ?? 0),
                'not_paid_count' => (int) ($notPaid[$id] ?? 0),
                'days_left' => isset($pace[$id]) ? (int) floor(max(0, $balance) / $pace[$id]) : null,
            ];
        }

        return $out;
    }

    /**
     * Every account that topped up in the window, closed ones too; internal
     * accounts are left out, as in the dormancy job.
     *
     * @return array{window_days: int, total_sen: int, count: int, resellers: int, largest: ?array{name: string, share_percent: int}}
     */
    public function summary(): array
    {
        $rows = $this->topups()
            ->where('created_at', '>=', CarbonImmutable::now()->subDays(self::WINDOW_DAYS))
            ->whereNotIn('owner_id', Reseller::query()->withTrashed()->whereNotNull('internal_reason')->select('id'))
            ->groupBy('owner_id')->selectRaw('owner_id, SUM(amount) as total, COUNT(*) as times')
            ->orderByDesc('total')->orderBy('owner_id')->get();

        $total = (int) $rows->sum('total');
        $largest = $rows->first();

        return [
            'window_days' => self::WINDOW_DAYS,
            'total_sen' => $total,
            'count' => (int) $rows->sum('times'),
            'resellers' => $rows->count(),
            'largest' => $largest === null || $total <= 0 ? null : [
                'name' => (string) Reseller::query()->withTrashed()->whereKey($largest->owner_id)->value('business_name'),
                'share_percent' => (int) round($largest->total * 100 / $total),
            ],
        ];
    }

    /**
     * Sen spent a day on orders, refunds taken off.
     *
     * @param  list<int>  $ids
     * @return array<int, float> only the resellers with enough orders to say
     */
    private function pacePerDay(array $ids, CarbonImmutable $now): array
    {
        $debit = WalletEntryType::Debit->value;
        $rows = LedgerEntry::query()
            ->where('owner_type', LedgerOwnerType::ResellerWallet->value)
            ->whereIn('owner_id', $ids)
            ->whereIn('type', [$debit, WalletEntryType::Refund->value])
            ->where('created_at', '>=', $now->subDays(self::PACE_DAYS))
            ->groupBy('owner_id')
            ->selectRaw('owner_id, -SUM(amount) as spent, SUM(CASE WHEN type = ? THEN 1 ELSE 0 END) as orders, MIN(CASE WHEN type = ? THEN created_at END) as first_order_at', [$debit, $debit])
            ->toBase()->get();

        $pace = [];
        foreach ($rows as $row) {
            if ((int) $row->spent <= 0 || (int) $row->orders < self::PACE_MIN_ORDERS) {
                continue;
            }
            $hours = CarbonImmutable::parse($row->first_order_at, 'UTC')->diffInHours($now);
            if ($hours >= self::PACE_MIN_HOURS) {
                $pace[(int) $row->owner_id] = (int) $row->spent / ($hours / 24);
            }
        }

        return $pace;
    }

    /** @return Builder<LedgerEntry> */
    private function topups(): Builder
    {
        return LedgerEntry::query()
            ->where('owner_type', LedgerOwnerType::ResellerWallet->value)
            ->where('type', WalletEntryType::Topup->value);
    }
}
