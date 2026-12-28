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
use App\Support\Keyset;
use App\Support\LongPdf;
use App\Support\MalaysiaTime;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;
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

        $month = MalaysiaTime::monthSql('created_at');

        return $this->rows($affiliate)->where('created_at', '<', self::openMonthStart()->utc())
            ->selectRaw("{$month} as month")->distinct()->orderByDesc('month')->toBase()->pluck('month')->all();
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
        $opening = $closing = null;
        $rates = $tierFees = $payouts = $adjustments = [];
        $commission = $discounts = 0;
        foreach ($this->lines($affiliate, $month, $opening, $closing) as [$e, $order, $discount]) {
            $dated = ['date' => self::local($e->created_at)->toDateString(), 'amount_sen' => (int) $e->amount];
            if ($e->type === 'order_profit' && $e->reason === null) {
                $rate = (string) ($order->affiliate_markup_pct ?? '-');
                $rates[$rate] ??= ['rate' => $rate, 'orders' => 0, 'order_amount_sen' => 0, 'commission_sen' => 0];
                $rates[$rate]['orders']++;
                $rates[$rate]['order_amount_sen'] += (int) ($order->final_amount ?? 0);
                $rates[$rate]['commission_sen'] += $e->amount + $discount;
                $commission += $e->amount;
                $discounts += $discount;
            } elseif ($e->type === 'affiliate_tier_fee') {
                $tierFees[] = $dated;
            } elseif ($e->type === 'withdrawal') {
                $payouts[] = $dated + ['ticket' => $e->reference_id];
            } else {
                // Anything else, so a future writer can never make the statement fail to tally (decision 3).
                $adjustments[] = $dated + ['reason' => $e->reason ?? Str::headline($e->type), 'order' => $e->reference_type === 'order' ? $order?->order_number : null];
            }
        }

        $ticket = Withdrawal::query()->where('owner_type', LedgerOwnerType::Affiliate->value)->where('owner_id', $affiliate->id)
            ->where('payout_period', CarbonImmutable::parse($month.'-01')->addMonthNoOverflow()->format('Y-m'))->first();

        return [
            'number' => sprintf('CS-%04d-%s', $affiliate->id, str_replace('-', '', $month)),
            'month' => $month,
            'month_label' => CarbonImmutable::parse($month.'-01')->format('F Y'),
            'affiliate' => $affiliate->business_name,
            'bank' => $ticket === null ? null : ['name' => $ticket->bank_name, 'account' => ContactMask::accountNo($ticket->bank_account_no), 'holder' => $ticket->bank_account_holder],
            'opening_sen' => $opening,
            'by_rate' => collect($rates)->sortKeys()->values()->all(),
            'promo_discounts_sen' => -$discounts,
            'commission_sen' => $commission,
            'tier_fees' => $tierFees,
            'payouts' => $payouts,
            'adjustments' => $adjustments,
            'closing_sen' => $closing,
            'note' => match (true) {
                $ticket !== null => ['kind' => 'ticket', 'ticket' => $ticket->id, 'amount_sen' => (int) $ticket->amount, 'remaining_sen' => $closing - (int) $ticket->amount],
                $closing < AffiliateWithdrawalService::MIN_PAYOUT_SEN => ['kind' => 'below_min', 'minimum_sen' => AffiliateWithdrawalService::MIN_PAYOUT_SEN],
                default => ['kind' => 'carried'],
            },
        ];
    }

    /**
     * The month's ledger rows, oldest first and a batch at a time, each with
     * its order (one the month has a commission row for) and the promo
     * discount that row gave away. Fails unless the rows carry the opening
     * balance to the closing one.
     *
     * @return Generator<int, array{0: LedgerEntry, 1: ?Order, 2: int}>
     */
    private function lines(Affiliate $affiliate, string $month, ?int &$opening = null, ?int &$closing = null): Generator
    {
        if ($affiliate->is_owned) {
            throw (new ModelNotFoundException)->setModel(Affiliate::class, [$affiliate->id]);
        }
        [$from, $to] = self::bounds($month);
        $inMonth = fn () => $this->rows($affiliate)->where('created_at', '>=', $from)->where('created_at', '<', $to);

        $opening = $closing = $this->ledger->balance(LedgerOwnerType::Affiliate, $affiliate->id, $from);
        $orders = $discounts = collect();
        $entries = Keyset::lazy($inMonth(), 'created_at', function (Collection $batch) use ($affiliate, $inMonth, &$orders, &$discounts) {
            $orders = Order::query()->with(['game:id,name', 'package:id,name'])->where('affiliate_id', $affiliate->id)
                ->whereIn('id', $inMonth()->where('type', 'order_profit')->whereIn('reference_id', $batch->pluck('reference_id')->filter()->unique()->values())->pluck('reference_id'))
                ->get()->keyBy('id');
            // ADR-158 decision 21: a promo the affiliate pays for is already off the order's commission row.
            $discounts = $this->promoDiscounts($orders);
        });
        foreach ($entries as $e) {
            $closing += (int) $e->amount;
            // Another kind of row (a payout) may carry a number that is also an order's id.
            $of = $e->type === 'order_profit' || $e->reference_type === 'order';
            yield [$e, $of ? $orders[$e->reference_id] ?? null : null, $of ? $discounts[$e->reference_id] ?? 0 : 0];
        }

        if ($closing !== $this->ledger->balance(LedgerOwnerType::Affiliate, $affiliate->id, $to)) {
            throw new LogicException("Commission statement {$month} for affiliate #{$affiliate->id} does not tally.");
        }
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
        $figures = $this->figures($affiliate, $month);

        return self::view($figures, $figures['adjustments'])->render();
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
            'bytes' => LongPdf::render($figures['adjustments'], fn (array $rows, bool $first, bool $last, bool $long) => self::view($figures, $rows, $first, $last, $long)),
        ];
    }

    /**
     * @param  array<string, mixed>  $figures
     * @param  array<int, array<string, mixed>>  $adjustments  one row each: the only list here that can grow long
     */
    private static function view(array $figures, array $adjustments, bool $first = true, bool $last = true, bool $long = false): View
    {
        return view('statements.affiliate-month', ['s' => $figures, 'seller' => PlatformSettings::current()->sellerBlock(), ...compact('adjustments', 'first', 'last', 'long')]);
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
        return Csv::toString(
            ['Order', 'Date (Kuala Lumpur)', 'Game', 'Package', 'Order amount (RM)', 'Delivery status', 'Markup %', 'Commission (RM)', 'Promo discount, already deducted (RM)', 'Customer name', 'Email', 'Phone', 'Player ID', 'Note'],
            LazyCollection::make(fn () => $this->lines($affiliate, $month))->filter(fn (array $line) => $line[0]->type === 'order_profit')->map(function (array $line) {
                [$e, $order, $discount] = $line;

                return [
                    $order?->order_number ?? '', self::local($e->created_at)->toDateString(), $order?->game?->name ?? '', $order?->package?->name ?? '',
                    Csv::rm($order?->final_amount), $order === null ? '' : Str::ucfirst(str_replace('_', ' ', $order->delivery_status->value)),
                    $order?->affiliate_markup_pct ?? '', Csv::rm((int) $e->amount), Csv::rm($e->reason === null ? $discount : 0),
                    $order?->customer_name ?? '', ContactMask::email($order?->customer_email) ?? '', ContactMask::phone($order?->customer_phone) ?? '',
                    $order === null ? '' : ($order->isLoginOrder() ? $order->publicPlayerLabel() : ContactMask::identifier($order->player_id) ?? ''),
                    $e->reason ?? '',
                ];
            }),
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
