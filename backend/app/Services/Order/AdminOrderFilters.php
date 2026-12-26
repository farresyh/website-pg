<?php

namespace App\Services\Order;

use App\Services\Region\Region;
use App\Services\Report\ReportService;
use App\Support\MalaysiaTime;
use App\Support\PhoneNumber;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Which orders the admin Orders screen shows: one definition for the list, its
 * KPI cards and its Excel export, so the three can never disagree
 * (ADR-092, ADR-108).
 */
final class AdminOrderFilters
{
    public function __construct(
        private readonly ReportService $reports,
    ) {}

    /**
     * ADR-108 — the full filter set shared between OrderController::index() (paginated
     * screen) and export() (unpaginated CSV stream) so the two can never
     * disagree about what "the current view" means. Decision 4 (search
     * widened to game name), 5 (source: reseller/affiliate/direct — an
     * affiliate order and the primary brand's own order both carry a
     * non-null affiliate_id, only `is_primary` tells them apart), 6
     * (game_id, exact match), 7 (date_from/date_to on created_at, KL
     * calendar-date strings, both inclusive — same shape as the Reports
     * page's own `@/lib/date-range`, ADR-088).
     */
    public function apply(Builder $query, Request $request): void
    {
        $this->applyStatus($query, $request->query('status'));

        // ADR-092 2026-11-26 addendum: applied only when sent, so a caller
        // that doesn't send it (an old link, Reports) sees every order.
        $payment = PaymentStatus::tryFrom((string) $request->query('payment'));
        $query->when($payment, fn ($q) => $q->where('payment_status', $payment->value));

        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('order_number', 'like', "%{$search}%")
                    ->orWhere('customer_email', 'like', "%{$search}%")
                    // ADR-136 2026-12-26 addendum, 11: what a customer without an order number can give.
                    ->orWhere('player_id', 'like', "%{$search}%")
                    ->orWhereHas('game', fn ($gq) => $gq->where('name', 'like', "%{$search}%"));
                if ($phone = PhoneNumber::canonical($search)) {
                    $q->orWhere('customer_phone_msisdn', $phone);
                }
            });
        }

        match ($request->query('source')) {
            'reseller' => $query->whereNotNull('wallet_reseller_id'),
            'affiliate' => $query
                ->whereNull('wallet_reseller_id')
                ->whereNotNull('affiliate_id')
                ->whereDoesntHave('affiliate', fn ($aq) => $aq->where('is_primary', true)),
            'direct' => $query
                ->whereNull('wallet_reseller_id')
                ->where(function ($q) {
                    $q->whereNull('affiliate_id')
                        ->orWhereHas('affiliate', fn ($aq) => $aq->where('is_primary', true));
                }),
            default => null,
        };

        // ADR-126 decision 25: a login order has a credential row; joki is Fixed.
        $hasLogin = fn ($q) => $q->selectRaw('1')->from('order_credentials')->whereColumn('order_credentials.order_id', 'orders.id');
        match ($request->query('type')) {
            'joki' => $query->joki(),
            'login' => $query->notJoki()->whereExists($hasLogin),
            'topup' => $query->notJoki()->whereNotExists($hasLogin),
            default => null,
        };

        // ADR-154 decision 28. Refused when unknown, never ignored: an ignored filter shows every order as if filtered.
        $request->validate(['region' => ['nullable', Rule::enum(Region::class)]]);
        $query->when($request->query('region'), fn ($q, $region) => $q->where('region', $region));

        if ($gameId = $request->query('game_id')) {
            $query->where('game_id', (int) $gameId);
        }

        // ADR-108 2026-10-04 addendum: KL calendar days, the same day
        // bounds Reports uses — a plain string compare against the UTC
        // column used to cut days at UTC midnight (08:00 KL).
        [$from, $toExclusive] = $this->reports->dateRangeFromDates(
            $this->validDate($request->query('date_from')),
            $this->validDate($request->query('date_to')),
        );
        $query->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($toExclusive, fn ($q) => $q->where('created_at', '<', $toExclusive));
    }

    /**
     * The status pills, and through summary() the KPI cards: one definition
     * per bucket, so a card's count is the list its click opens (ADR-092
     * 2026-11-26 addendum).
     */
    public function applyStatus(Builder $query, mixed $status): void
    {
        match ($status) {
            // ADR-108 decision 1 — shares Order::scopeNeedsAction() with
            // summary(), so an already-compensated order (voucher/
            // wallet-refund/restore) never shows up asking for one.
            // ADR-126 F4: a joki is on the Joki board's "needs voucher".
            'need_action' => $query->needsAction()->notJoki(),
            // ADR-108 addendum 2026-10-09 — every failed delivery, compensated
            // or not; Reports' "View failed orders" opens this.
            'failed' => $query->where('delivery_status', DeliveryStatus::Failed->value),
            'needs_review' => $query->where('delivery_status', DeliveryStatus::NeedsReview->value),
            'processing' => $query->whereIn('delivery_status', DeliveryStatus::inProgress()),
            'completed' => $query->where('delivery_status', DeliveryStatus::Delivered->value),
            'today' => $query->where('created_at', '>=', $this->todayKl()[0])->where('created_at', '<', $this->todayKl()[1]),
            default => null,
        };
    }

    /** A plain-language line for the Summary sheet: which orders this export holds. */
    public function describe(Request $request): string
    {
        $parts = array_filter([
            $request->query('status') ? 'tab: '.$request->query('status') : null,
            PaymentStatus::tryFrom((string) $request->query('payment')) ? 'payment: '.$request->query('payment') : null,
            $request->query('source') ? 'source: '.$request->query('source') : null,
            in_array($request->query('type'), ['joki', 'login', 'topup'], true) ? 'type: '.$request->query('type') : null,
            $request->query('game_id') ? 'game #'.$request->query('game_id') : null,
            Region::tryFrom((string) $request->query('region'))?->label(),
            $request->query('search') ? 'search: "'.$request->query('search').'"' : null,
            $this->validDate($request->query('date_from')) ? 'created from '.$request->query('date_from') : null,
            $this->validDate($request->query('date_to')) ? 'created to '.$request->query('date_to') : null,
        ]);

        return $parts === [] ? 'All orders (no filter)' : implode(', ', $parts).' — dates in Kuala Lumpur time';
    }

    private function validDate(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
    }

    /**
     * Today in Kuala Lumpur, as UTC bounds.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function todayKl(): array
    {
        $today = now(MalaysiaTime::TIMEZONE)->toDateString();

        return $this->reports->dateRangeFromDates($today, $today);
    }
}
