<?php

namespace App\Services\Report;

use App\Models\BudgetEnvelopePosting;
use App\Models\Campaign;
use App\Models\Order;
use App\Models\PlatformSettings;
use App\Models\PromoCodeClick;
use App\Models\PromoCodeRedemption;
use App\Services\Accounting\EnvelopePostingType;
use App\Services\Accounting\RecognisedRevenue;
use App\Services\Campaign\CampaignFeeSchedule;
use App\Services\Campaign\PromoCustomer;
use App\Services\Order\PaymentStatus;
use App\Support\MalaysiaTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * KOL campaigns: the scorecard and who each campaign brought in, on
 * Reports' own sales and profit (`ReportQuery`).
 */
final class CampaignReport
{
    public function __construct(private readonly ReportQuery $query) {}

    /**
     * ADR-118 V14: the campaign scorecard, one row per campaign (with its
     * codes), for the range. Null bounds = cumulative.
     *
     * - Sales and profit are Reports' own: sales on `paid_at`, profit from
     *   the ledger on its recognition date. "Redeemed" orders carry the
     *   promo; "attributed only" are a KOL customer's later orders (V6).
     * - New customers are the committed redemptions whose order was paid in
     *   the range. Qualified = first order ≥ the panel minimum, or they
     *   bought again (any time since). Returned / 30-day repeat follow them.
     * - Fees are the accrued schedule for the months the range touches,
     *   never payment dates, so CAC doesn't spike in a prepaying month.
     *
     * ponytail: customer matching is a PHP pass over KOL orders through the
     * one PromoCustomer seam; fine at a few hundred KOL customers.
     *
     * @return array<int, array<string, mixed>> keyed by campaign id
     */
    public function campaignBreakdown(?CarbonImmutable $from, ?CarbonImmutable $toExclusive): array
    {
        $campaigns = Campaign::query()->with(['fees', 'promoCodes'])->orderBy('id')->get();
        $codeCampaign = $campaigns->flatMap(fn (Campaign $c) => $c->promoCodes->mapWithKeys(fn ($p) => [$p->id => $c->id]))->all();

        // code * 2 + (attributed only ? 1 : 0): two buckets per code in one grouped query.
        $key = 'orders.attributed_promo_code_id * 2 + CASE WHEN '.Order::REDEEMED_ITS_KOL_CODE_SQL.' THEN 0 ELSE 1 END';
        $sales = $this->query->salesByGroup($this->query->scopedOrders($from, $toExclusive, ReportScope::all())->whereNotNull('attributed_promo_code_id'), $key);
        $profit = $this->query->profitByGroup($from, $toExclusive, ReportScope::all(), $key);

        $clicks = PromoCodeClick::query()
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($toExclusive, fn ($q) => $q->where('created_at', '<', $toExclusive))
            ->groupBy('promo_code_id')->selectRaw('promo_code_id, COUNT(*) as n')->pluck('n', 'promo_code_id');
        $discounts = app(RecognisedRevenue::class)->promoDiscountByCode($from, $toExclusive);

        $redemptions = PromoCodeRedemption::query()
            ->kept()
            ->whereHas('order', fn ($q) => $q->where('is_test', false)->whereNotNull('paid_at')
                ->when($from, fn ($q) => $q->where('paid_at', '>=', $from))
                ->when($toExclusive, fn ($q) => $q->where('paid_at', '<', $toExclusive)))
            ->with(['order.game:id,family', 'order.voucherRedemption.voucher'])
            ->get()
            ->groupBy('promo_code_id');
        // Every later order of a KOL customer, any date: "did they come back?"
        $laterOrders = Order::query()
            ->attributedOnly()
            ->where('is_test', false)->where('payment_status', PaymentStatus::Paid->value)
            ->with(['game:id,family', 'voucherRedemption.voucher'])
            ->get(['id', 'game_id', 'customer_email', 'customer_phone_msisdn', 'player_id', 'server_id', 'paid_at', 'attributed_promo_code_id', 'selling_price'])
            // ADR-153 decision 11: coming back on a marketing voucher alone is not a return.
            ->filter(fn (Order $o) => $o->selling_price - $o->marketingVoucherPaidSen() > 0)
            ->groupBy('attributed_promo_code_id');
        $voucherCost = $this->campaignVoucherCost($from, $toExclusive);

        $settings = PlatformSettings::current();
        $fees = app(CampaignFeeSchedule::class);
        $rows = [];

        foreach ($campaigns as $campaign) {
            $codes = [];
            $firsts = collect();

            foreach ($campaign->promoCodes as $code) {
                $redeemed = $sales->get($code->id * 2);
                $only = $sales->get($code->id * 2 + 1);
                $codeRedemptions = $redemptions->get($code->id, collect());
                $firsts = $firsts->concat($codeRedemptions->map(fn (PromoCodeRedemption $r) => [
                    'order' => $r->order,
                    'customer' => PromoCustomer::forOrder($r->order),
                    'later' => $laterOrders->get($code->id, collect()),
                ]));

                $codes[] = [
                    'promo_code_id' => $code->id,
                    'code' => $code->code,
                    'clicks' => (int) ($clicks[$code->id] ?? 0),
                    'redemptions' => $codeRedemptions->count(),
                    'new_customers' => $this->distinctCustomers($codeRedemptions->map(fn ($r) => PromoCustomer::forOrder($r->order))),
                    'sales_sen' => (int) ($redeemed->sales ?? 0) + (int) ($only->sales ?? 0),
                    'redeemed' => ['sales_sen' => (int) ($redeemed->sales ?? 0), 'profit_sen' => $profit->get($code->id * 2)['platform'] ?? 0, 'orders' => (int) ($redeemed->orders_count ?? 0)],
                    'attributed_only' => ['sales_sen' => (int) ($only->sales ?? 0), 'profit_sen' => $profit->get($code->id * 2 + 1)['platform'] ?? 0, 'orders' => (int) ($only->orders_count ?? 0)],
                    'discount_sen' => (int) ($discounts[$code->id] ?? 0),
                ];
            }

            $sum = fn (string $field, string $sub) => array_sum(array_map(fn ($c) => $c[$field][$sub], $codes));
            // ADR-153 decision 11: the customer's own spend, not what a marketing voucher paid.
            $paid = fn (Order $o) => (int) $o->selling_price - $o->marketingVoucherPaidSen();
            $firstValues = $firsts->map(fn ($f) => $paid($f['order']))->sort()->values();
            $returned = $firsts->map(fn ($f) => $f['later']
                ->filter(fn (Order $o) => $o->paid_at > $f['order']->paid_at && PromoCustomer::forOrder($o)->sameAs($f['customer']))
                ->min('paid_at'));
            $qualified = $firsts->filter(fn ($f, $i) => $paid($f['order']) >= $settings->campaign_qualified_min_sen || $returned[$i] !== null)->count();
            $feesSen = $this->campaignFeesIn($fees, $campaign, $from, $toExclusive);
            $voucherSen = (int) ($voucherCost[$campaign->id] ?? 0);
            $profitSen = $sum('redeemed', 'profit_sen') + $sum('attributed_only', 'profit_sen');

            $rows[$campaign->id] = [
                'clicks' => array_sum(array_column($codes, 'clicks')),
                'redemptions' => array_sum(array_column($codes, 'redemptions')),
                'new_customers' => $this->distinctCustomers($firsts->pluck('customer')),
                'qualified_new_customers' => $qualified,
                'median_first_order_sen' => $firstValues->isEmpty() ? null : (int) $firstValues->median(),
                'returned_customers' => $returned->filter()->count(),
                'repeat_30d_customers' => $returned->filter(fn ($at, $i) => $at !== null && $at->lte($firsts[$i]['order']->paid_at->copy()->addDays(30)))->count(),
                'redeemed' => ['sales_sen' => $sum('redeemed', 'sales_sen'), 'profit_sen' => $sum('redeemed', 'profit_sen'), 'orders' => $sum('redeemed', 'orders')],
                'attributed_only' => ['sales_sen' => $sum('attributed_only', 'sales_sen'), 'profit_sen' => $sum('attributed_only', 'profit_sen'), 'orders' => $sum('attributed_only', 'orders')],
                'discount_sen' => array_sum(array_column($codes, 'discount_sen')),
                'fees_accrued_sen' => $feesSen,
                // ADR-153 decision 12: charges less returns of the marketing vouchers given for it.
                'voucher_cost_sen' => $voucherSen,
                'cac_sen' => $qualified > 0 ? intdiv($feesSen + $voucherSen, $qualified) : null,
                'net_sen' => $profitSen - $feesSen - $voucherSen,
                'codes' => $codes,
            ];
        }

        return $rows;
    }

    /**
     * ADR-153 decision 12: per campaign, what its marketing vouchers cost
     * their envelope in the range (charges less returns), by posting date.
     *
     * @return Collection<int, int>
     */
    private function campaignVoucherCost(?CarbonImmutable $from, ?CarbonImmutable $toExclusive): Collection
    {
        return BudgetEnvelopePosting::query()
            ->join('vouchers', 'vouchers.id', '=', 'budget_envelope_postings.voucher_id')
            ->whereNotNull('vouchers.campaign_id')
            ->where('budget_envelope_postings.type', EnvelopePostingType::MarketingVoucher->value)
            ->when($from, fn ($q) => $q->whereDate('budget_envelope_postings.transaction_date', '>=', $from->setTimezone(MalaysiaTime::TIMEZONE)->toDateString()))
            ->when($toExclusive, fn ($q) => $q->whereDate('budget_envelope_postings.transaction_date', '<', $toExclusive->setTimezone(MalaysiaTime::TIMEZONE)->toDateString()))
            ->groupBy('vouchers.campaign_id')
            ->selectRaw('vouchers.campaign_id, -SUM(budget_envelope_postings.amount_sen) as cost')
            ->pluck('cost', 'campaign_id')
            ->map(fn ($sen) => (int) $sen);
    }

    /**
     * ADR-118 V25: who a campaign brought in, on the scorecard's own orders,
     * so its rows add up to the campaign's all-time sales.
     *
     * ponytail: the same PHP pass as campaignBreakdown(); fine at a few hundred KOL customers.
     *
     * @return list<array<string, mixed>>
     */
    public function campaignCustomers(Campaign $campaign): array
    {
        $codes = $campaign->promoCodes->pluck('code', 'id');

        $orders = $this->query->scopedOrders(null, null, ReportScope::all())
            ->whereIn('attributed_promo_code_id', $codes->keys())
            ->with('game:id,family')
            ->select(['id', 'order_number', 'game_id', 'customer_email', 'customer_phone', 'customer_phone_msisdn', 'player_id', 'server_id', 'paid_at', 'promo_code_id', 'attributed_promo_code_id'])
            ->selectRaw(Order::netSalesSql().' as net_sales_sen')
            ->get()
            ->keyBy('id');

        $unclaimed = $orders->filter(fn (Order $o) => $o->promo_code_id !== $o->attributed_promo_code_id);

        return PromoCodeRedemption::query()
            ->kept()
            ->whereIn('promo_code_id', $codes->keys())
            ->whereIn('order_id', $orders->keys())
            ->orderBy('id')
            ->get()
            ->map(function (PromoCodeRedemption $redemption) use ($orders, $codes, &$unclaimed) {
                $first = $orders->get($redemption->order_id);
                $customer = PromoCustomer::forOrder($first);
                $later = $unclaimed->filter(fn (Order $o) => $o->attributed_promo_code_id === $redemption->promo_code_id
                    && PromoCustomer::forOrder($o)->sameAs($customer));
                $unclaimed = $unclaimed->diffKeys($later);

                return [
                    'email' => $first->customer_email,
                    'phone' => $first->customer_phone,
                    'code' => $codes->get($redemption->promo_code_id),
                    'first_order_number' => $first->order_number,
                    'first_paid_at' => $first->paid_at->toIso8601String(),
                    'first_order_sales_sen' => (int) $first->net_sales_sen,
                    'later_orders' => $later->count(),
                    'later_sales_sen' => (int) $later->sum('net_sales_sen'),
                    'last_paid_at' => ($later->max('paid_at') ?? $first->paid_at)->toIso8601String(),
                ];
            })
            ->values()
            ->all();
    }

    /** V5's identity seam: customers matching on any detail count once. */
    private function distinctCustomers(Collection $customers): int
    {
        $seen = [];

        foreach ($customers as $customer) {
            if (! collect($seen)->contains(fn (PromoCustomer $s) => $s->sameAs($customer))) {
                $seen[] = $customer;
            }
        }

        return count($seen);
    }

    /** V14: the accrued fee for every KL month the range touches (cumulative: through this month). */
    private function campaignFeesIn(CampaignFeeSchedule $fees, Campaign $campaign, ?CarbonImmutable $from, ?CarbonImmutable $toExclusive): int
    {
        $first = $campaign->fees->first()?->from_month;

        if ($first === null) {
            return 0;
        }

        $month = $from === null ? CarbonImmutable::parse($first) : $from->setTimezone(MalaysiaTime::TIMEZONE)->startOfMonth();
        $last = ($toExclusive === null ? CarbonImmutable::now(MalaysiaTime::TIMEZONE) : $toExclusive->subSecond()->setTimezone(MalaysiaTime::TIMEZONE))->startOfMonth();
        $total = 0;

        for (; $month->format('Y-m') <= $last->format('Y-m'); $month = $month->addMonthNoOverflow()) {
            $total += $fees->feeForMonth($campaign, $month->format('Y-m'));
        }

        return $total;
    }
}
