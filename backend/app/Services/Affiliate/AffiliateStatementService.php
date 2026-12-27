<?php

namespace App\Services\Affiliate;

use App\Models\Affiliate;
use App\Models\Campaign;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\PlatformSettings;
use App\Models\PromoCodeRedemption;
use App\Models\Withdrawal;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Support\ContactMask;
use App\Support\Csv;
use App\Support\MalaysiaTime;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * ADR-152: an Affiliate's monthly Commission Statement, a statement of
 * account read from its own ledger rows on one date basis (`created_at`,
 * the same as the payout cut-off). One figures() feeds the PDF, the CSV and
 * the month-end pack.
 *
 * `ledger_entries` has no tenant scope (see AffiliateEarningsService), so
 * every read filters `owner_type`/`owner_id` against the Affiliate passed in,
 * and orders are read by the rows' `reference_id` within that Affiliate.
 * Computed on demand: a past month's ledger rows cannot move, and the one
 * other input (the bank) is the payout ticket's own snapshot.
 */
final class AffiliateStatementService
{
    public function __construct(private readonly LedgerService $ledger) {}

    /**
     * Ended months with at least one ledger row, newest first.
     *
     * @return list<string> `Y-m`
     */
    public function months(Affiliate $affiliate): array
    {
        if ($affiliate->is_owned) {
            return [];
        }

        // ponytail: one row read per ledger entry (~6k a year at PajoStore's rate); group in SQL if an owner nears 100k rows.
        return $this->rows($affiliate)
            ->where('created_at', '<', self::openMonthStart()->utc())
            ->pluck('created_at')
            ->map(fn ($at) => $at->setTimezone(MalaysiaTime::TIMEZONE)->format('Y-m'))
            ->unique()->sortDesc()->values()->all();
    }

    /**
     * Non-owned affiliates (deleted ones too) with a ledger row in the month: the month-end pack's set.
     *
     * @return Collection<int, Affiliate>
     */
    public function affiliatesWithActivity(string $month): Collection
    {
        [$from, $to] = self::bounds($month);
        $ids = LedgerEntry::query()->where('owner_type', LedgerOwnerType::Affiliate->value)
            ->where('created_at', '>=', $from)->where('created_at', '<', $to)->distinct()->pluck('owner_id');

        return Affiliate::withTrashed()->whereIn('id', $ids)->where('is_owned', false)->orderBy('id')->get();
    }

    /** @return array<string, mixed> */
    public function figures(Affiliate $affiliate, string $month): array
    {
        if ($affiliate->is_owned) {
            throw (new ModelNotFoundException)->setModel(Affiliate::class, [$affiliate->id]);
        }
        [$from, $to] = self::bounds($month);

        $entries = $this->rows($affiliate)->where('created_at', '>=', $from)->where('created_at', '<', $to)
            ->orderBy('created_at')->orderBy('id')->get();
        $orders = Order::query()->with(['game:id,name', 'package:id,name'])->where('affiliate_id', $affiliate->id)
            ->whereIn('id', $entries->where('type', 'order_profit')->pluck('reference_id'))->get()->keyBy('id');

        $opening = $this->ledger->balance(LedgerOwnerType::Affiliate, $affiliate->id, $from);
        $closing = $opening + (int) $entries->sum('amount');
        if ($closing !== $this->ledger->balance(LedgerOwnerType::Affiliate, $affiliate->id, $to)) {
            throw new LogicException("Commission statement {$month} for affiliate #{$affiliate->id} does not tally.");
        }

        $commission = $entries->filter(fn (LedgerEntry $e) => $e->type === 'order_profit' && $e->reason === null);
        // ADR-158 decision 21: a promo the affiliate pays for is already off the order's commission row.
        $discounts = $this->promoDiscounts($orders);
        $discount = fn (LedgerEntry $e) => $discounts[$e->reference_id] ?? 0;
        $dated = fn (LedgerEntry $e, array $extra = []) => ['date' => self::local($e->created_at)->toDateString(), 'amount_sen' => (int) $e->amount] + $extra;

        $ticket = Withdrawal::query()->where('owner_type', LedgerOwnerType::Affiliate->value)->where('owner_id', $affiliate->id)
            ->where('payout_period', CarbonImmutable::parse($month.'-01')->addMonthNoOverflow()->format('Y-m'))->first();

        return [
            'number' => sprintf('CS-%04d-%s', $affiliate->id, str_replace('-', '', $month)),
            'month' => $month,
            'month_label' => CarbonImmutable::parse($month.'-01')->format('F Y'),
            'affiliate' => $affiliate->business_name,
            'bank' => $ticket === null ? null : ['name' => $ticket->bank_name, 'account' => ContactMask::accountNo($ticket->bank_account_no), 'holder' => $ticket->bank_account_holder],
            'opening_sen' => $opening,
            'by_rate' => $commission->groupBy(fn (LedgerEntry $e) => (string) ($orders[$e->reference_id]->affiliate_markup_pct ?? '-'))
                ->sortKeys()
                ->map(fn (Collection $g, string $rate) => [
                    'rate' => $rate,
                    'orders' => $g->count(),
                    'order_amount_sen' => (int) $g->sum(fn (LedgerEntry $e) => $orders[$e->reference_id]->final_amount ?? 0),
                    'commission_sen' => (int) $g->sum(fn (LedgerEntry $e) => $e->amount + $discount($e)),
                ])->values()->all(),
            'promo_discounts_sen' => -(int) $commission->sum($discount),
            'commission_sen' => (int) $commission->sum('amount'),
            'tier_fees' => $entries->where('type', 'affiliate_tier_fee')->map(fn ($e) => $dated($e))->values()->all(),
            'payouts' => $entries->where('type', 'withdrawal')->map(fn ($e) => $dated($e, ['ticket' => $e->reference_id]))->values()->all(),
            // Anything else, so a future writer can never make the statement fail to tally (decision 3).
            'adjustments' => $entries->diffKeys($commission)
                ->reject(fn (LedgerEntry $e) => in_array($e->type, ['affiliate_tier_fee', 'withdrawal'], true))
                ->map(fn ($e) => $dated($e, ['reason' => $e->reason ?? Str::headline($e->type), 'order' => $e->reference_type === 'order' ? $orders[$e->reference_id]->order_number ?? null : null]))->values()->all(),
            'closing_sen' => $closing,
            'note' => match (true) {
                $ticket !== null => ['kind' => 'ticket', 'ticket' => $ticket->id, 'amount_sen' => (int) $ticket->amount, 'remaining_sen' => $closing - (int) $ticket->amount],
                $closing < AffiliateWithdrawalService::MIN_PAYOUT_SEN => ['kind' => 'below_min', 'minimum_sen' => AffiliateWithdrawalService::MIN_PAYOUT_SEN],
                default => ['kind' => 'carried'],
            },
            'entries' => $entries,
            'orders' => $orders,
            'order_discounts' => $discounts,
        ];
    }

    /**
     * What each order's commission row gave away: the whole discount, or the
     * kept part of a partly delivered order. A fully returned one still shows
     * the whole: its delivery row and the reversal are both in the ledger, and
     * a past month must read the same after it.
     *
     * @param  Collection<int, Order>  $orders
     * @return Collection<int, int> by order id
     */
    private function promoDiscounts(Collection $orders): Collection
    {
        return PromoCodeRedemption::query()
            ->whereIn('order_id', $orders->keys())
            ->whereHas('promoCode.campaign', fn (Builder $q) => $q->where('funded_by', Campaign::FUNDED_BY_AFFILIATE))
            ->get()
            ->mapWithKeys(fn (PromoCodeRedemption $r) => [$r->order_id => $r->heldSen() ?: $r->amount_sen]);
    }

    /** The statement of account as HTML (the PDF's source; tests read it as text). */
    public function html(Affiliate $affiliate, string $month): string
    {
        return self::view($this->figures($affiliate, $month));
    }

    /** @return array{filename: string, bytes: string} */
    public function pdf(Affiliate $affiliate, string $month): array
    {
        return self::render($this->figures($affiliate, $month));
    }

    /**
     * The PDF of figures already built (the month-end pack checks them first).
     *
     * @param  array<string, mixed>  $figures
     * @return array{filename: string, bytes: string}
     */
    public static function render(array $figures): array
    {
        return [
            'filename' => sprintf('commission-statement-%s-%s.pdf', Str::slug($figures['affiliate']), $figures['month']),
            'bytes' => Pdf::loadHTML(self::view($figures))->output(),
        ];
    }

    /** @param  array<string, mixed>  $figures */
    private static function view(array $figures): string
    {
        return view('statements.affiliate-month', ['s' => $figures, 'seller' => PlatformSettings::current()->sellerBlock()])->render();
    }

    /** The one download response, for the portal, the admin and any later reader (decision 7). */
    public function download(Affiliate $affiliate, string $month, string $format): Response
    {
        if ($format === 'pdf') {
            $pdf = $this->pdf($affiliate, $month);

            return response($pdf['bytes'], 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$pdf['filename'].'"']);
        }

        $filename = sprintf('commission-orders-%s-%s.csv', Str::slug($affiliate->business_name), $month);

        return response($this->csv($affiliate, $month), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="'.$filename.'"']);
    }

    /** Decision 4: one row per commission line; contacts masked except the name (founder, Q5). */
    public function csv(Affiliate $affiliate, string $month): string
    {
        $s = $this->figures($affiliate, $month);

        return Csv::toString(
            ['Order', 'Date (Kuala Lumpur)', 'Game', 'Package', 'Order amount (RM)', 'Delivery status', 'Markup %', 'Commission (RM)', 'Promo discount, already deducted (RM)', 'Customer name', 'Email', 'Phone', 'Player ID', 'Note'],
            $s['entries']->where('type', 'order_profit')->map(function (LedgerEntry $e) use ($s) {
                $order = $s['orders'][$e->reference_id] ?? null;

                return [
                    $order?->order_number ?? '', self::local($e->created_at)->toDateString(), $order?->game?->name ?? '', $order?->package?->name ?? '',
                    Csv::rm($order?->final_amount), $order === null ? '' : Str::ucfirst(str_replace('_', ' ', $order->delivery_status->value)),
                    $order?->affiliate_markup_pct ?? '', Csv::rm((int) $e->amount), Csv::rm($e->reason === null ? $s['order_discounts'][$e->reference_id] ?? 0 : 0),
                    $order?->customer_name ?? '', ContactMask::email($order?->customer_email) ?? '', ContactMask::phone($order?->customer_phone) ?? '',
                    $order === null ? '' : ($order->isLoginOrder() ? $order->publicPlayerLabel() : ContactMask::identifier($order->player_id) ?? ''),
                    $e->reason ?? '',
                ];
            })->values(),
            bom: true,
        );
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} UTC bounds of an ended Malaysia month, else not found */
    public static function bounds(string $month): array
    {
        $start = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1
            ? CarbonImmutable::parse($month.'-01 00:00:00', MalaysiaTime::TIMEZONE)
            : null;
        if ($start === null || $start >= self::openMonthStart()) {
            throw (new ModelNotFoundException)->setModel(LedgerEntry::class);
        }

        return [$start->utc(), $start->addMonthNoOverflow()->utc()];
    }

    private function rows(Affiliate $affiliate)
    {
        return LedgerEntry::query()->where('owner_type', LedgerOwnerType::Affiliate->value)->where('owner_id', $affiliate->id);
    }

    private static function openMonthStart(): CarbonImmutable
    {
        return CarbonImmutable::now(MalaysiaTime::TIMEZONE)->startOfMonth();
    }

    private static function local($at): CarbonImmutable
    {
        return CarbonImmutable::instance($at)->setTimezone(MalaysiaTime::TIMEZONE);
    }
}
