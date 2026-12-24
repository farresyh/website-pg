<?php

namespace App\Services\Clipper;

use App\Models\Clip;
use App\Models\Clipper;
use App\Models\ClipperPlatformAccount;
use App\Models\LedgerEntry;
use App\Models\Withdrawal;
use App\Services\Clip\ClipCreditService;
use App\Services\Clip\ClipRow;
use App\Services\Clip\ClipStatus;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Withdrawal\WithdrawalStatus;
use App\Support\ContactMask;
use App\Support\MalaysiaTime;
use Carbon\CarbonImmutable;

/**
 * ADR-148 F3, PR 8 addendum G2: the clipper's Overview and Earnings figures, all computed from the
 * ledger, withdrawals and review state at the moment of reading; nothing here is stored.
 *
 * Money stages (F3): In review = R_now (W1); Ready = balance − In review − the Pending ticket
 * (not yet debited); In payout = Pending + Approved-not-completed; Paid = Completed. Ready can
 * be negative after a clawback (decision 37), shown as owed.
 */
final class ClipperOverviewService
{
    public function __construct(
        private readonly ClipperPayoutService $payouts,
        private readonly ClipCreditService $credits,
        private readonly ClipperCampaignService $campaigns,
    ) {}

    /** @return array<string, int> */
    public function ladder(int $clipperId, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $amounts = $this->payouts->amounts($clipperId, $now->setTimezone(MalaysiaTime::TIMEZONE)->startOfMonth());
        $tickets = Withdrawal::query()->where('owner_type', LedgerOwnerType::Clipper->value)->where('owner_id', $clipperId)
            ->groupBy('status')->selectRaw('status, SUM(amount) as total')->pluck('total', 'status')->map(fn ($v) => (int) $v);
        $pending = $tickets[WithdrawalStatus::Pending->value] ?? 0;
        $ready = $amounts['balance_now'] - $amounts['reserve_now'] - $pending;

        return [
            'in_review_sen' => $amounts['reserve_now'],
            'ready_sen' => $ready,
            // Part of Ready, so never more than it: a counting clip's earlier credits may be paid out already.
            'still_counting_sen' => min($this->stillCountingSen($clipperId, $now), max(0, $ready)),
            'in_payout_sen' => $pending + ($tickets[WithdrawalStatus::Approved->value] ?? 0),
            'paid_sen' => $tickets[WithdrawalStatus::Completed->value] ?? 0,
        ];
    }

    /** @return array<string, mixed> */
    public function overview(Clipper $clipper, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $recent = Clip::query()->where('clipper_id', $clipper->id)->with(ClipRow::WITH)->orderByDesc('id')->limit(3)->get();
        $earned = $this->credits->netCreditedByClip($recent->pluck('id')->all());
        $mine = Clip::query()->where('clipper_id', $clipper->id)->distinct()->pluck('campaign_id')->all();
        $ladder = $this->ladder($clipper->id, $now);

        return [
            'metrics' => [
                // Founder, 2026-12-03: the counted views of clips submitted in the last 30 days.
                'views_30d' => (int) Clip::query()->where('clipper_id', $clipper->id)->where('submitted_at', '>=', $now->subDays(30))->sum('counted_views'),
                'earned_this_month_sen' => $this->earnedThisMonthSen($clipper->id, $now),
                'ready_sen' => $ladder['ready_sen'],
                'clips_submitted' => Clip::query()->where('clipper_id', $clipper->id)->count(),
            ],
            'ladder' => $ladder,
            'next_payout' => $this->nextPayout($clipper, $ladder['ready_sen'], $now),
            'recent_clips' => $recent->map(fn (Clip $c) => ClipRow::present($c, $earned[$c->id] ?? 0))->values(),
            'your_campaigns' => collect($this->campaigns->marketplace($clipper->id))
                ->filter(fn (array $c) => in_array($c['id'], $mine, true))->values(),
            'has_connected_account' => ClipperPlatformAccount::query()->connected()->where('clipper_id', $clipper->id)->exists(),
        ];
    }

    /** @return array<string, mixed> */
    public function nextPayout(Clipper $clipper, int $readySen, CarbonImmutable $now): array
    {
        $terms = ClipperPayoutService::terms($clipper->bank_country);
        $month = $now->setTimezone(MalaysiaTime::TIMEZONE)->startOfMonth()->addMonth();

        return [
            'period' => $month->format('Y-m'),
            'amount_sen' => max(0, $readySen),
            'min_sen' => $terms['min'],
            // An estimate from the setting; the actual fee is recorded when it is paid (S16).
            'transfer_fee_sen' => $terms['transfer_fee'],
            'method' => $clipper->hasBankDetails() ? [
                'bank_name' => $clipper->bank_name,
                'bank_account_no' => ContactMask::accountNo($clipper->bank_account_no),
                'bank_country' => $clipper->bank_country,
            ] : null,
        ];
    }

    /** F3: the clipper's credits net of reversals in the Malaysia month (decision 36's accrual). */
    private function earnedThisMonthSen(int $clipperId, CarbonImmutable $now): int
    {
        $start = $now->setTimezone(MalaysiaTime::TIMEZONE)->startOfMonth();

        return (int) LedgerEntry::query()
            ->where('owner_type', LedgerOwnerType::Clipper->value)->where('owner_id', $clipperId)
            ->where('reference_type', 'clip')
            ->where('created_at', '>=', $start->utc())->where('created_at', '<', $start->addMonth()->utc())
            ->sum('amount');
    }

    /** F3's "of which still counting": credits of clips inside their 30 days, not awaiting review. */
    private function stillCountingSen(int $clipperId, CarbonImmutable $now): int
    {
        return (int) LedgerEntry::query()
            ->where('owner_type', LedgerOwnerType::Clipper->value)->where('owner_id', $clipperId)
            ->where('reference_type', 'clip')
            ->whereIn('reference_id', Clip::query()->select('id')->where('clipper_id', $clipperId)
                ->where('status', ClipStatus::Tracking->value)->where('tracking_ends_at', '>', $now)
                ->whereNull('open_review_id'))
            ->sum('amount');
    }
}
