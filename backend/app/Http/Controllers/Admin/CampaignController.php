<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Campaign\CampaignMarginCheckRequest;
use App\Http\Requests\Campaign\StoreCampaignFeeRequest;
use App\Http\Requests\Campaign\StoreCampaignRequest;
use App\Http\Requests\Campaign\StorePromoCodeRequest;
use App\Http\Requests\Campaign\UpdateCampaignFeeRequest;
use App\Http\Requests\Campaign\UpdateCampaignRequest;
use App\Http\Requests\Campaign\UpdateCampaignSettingsRequest;
use App\Http\Requests\Campaign\UpdatePromoCodeRequest;
use App\Models\AccountingTask;
use App\Models\Affiliate;
use App\Models\Campaign;
use App\Models\CampaignFee;
use App\Models\CampaignMonthStatement;
use App\Models\PlatformSettings;
use App\Models\PromoCode;
use App\Services\Accounting\AccountingTaskService;
use App\Services\Campaign\CampaignFeeSchedule;
use App\Services\Campaign\CampaignService;
use App\Services\Campaign\CampaignStatementPdf;
use App\Services\Campaign\PromoPackageCheck;
use App\Services\Report\CampaignReport;
use App\Services\Report\ReportService;
use App\Support\MalaysiaTime;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * ADR-118 V15/V17/V19, PR 4: the admin Campaigns page. Money rules live in
 * CampaignFeeSchedule (fees, closed months) and CampaignService (the
 * margin floor); the scorecard is CampaignReport::campaignBreakdown(), so
 * its profit is the ledger's, as on Reports.
 */
class CampaignController extends Controller
{
    public function __construct(
        private readonly CampaignFeeSchedule $fees,
        private readonly CampaignService $campaigns,
        private readonly ReportService $reports,
        private readonly CampaignReport $campaignReport,
    ) {}

    /** The list with its scorecard: the chosen range beside the cumulative figures. */
    public function index(Request $request): JsonResponse
    {
        [$range, $cumulative] = $this->scorecards($request);
        $settings = PlatformSettings::current();

        $campaigns = Campaign::query()->with(['fees', 'promoCodes:id,campaign_id,code,is_active'])->orderByDesc('id')->get()
            ->map(fn (Campaign $c) => [
                ...$this->summary($c),
                'range' => $range[$c->id],
                'cumulative' => $cumulative[$c->id],
                'verdict' => $this->verdict($c, $cumulative[$c->id], $settings),
            ]);

        return response()->json(['campaigns' => $campaigns, 'settings' => $this->settings($settings)]);
    }

    public function store(StoreCampaignRequest $request): JsonResponse
    {
        $data = $request->validated();
        $campaign = $this->fees->createCampaign($data['name'], $data['monthly_fee_sen'], $data['from_month'], $data['to_month'] ?? null, $request->user()->id, (int) ($data['revenue_share_bp'] ?? 0), $data['revenue_share_cap_sen'] ?? null);

        return response()->json(['id' => $campaign->id], 201);
    }

    /** V24: an ended campaign stops accruing. A fee with a last month keeps it. */
    private function endFee(Campaign $campaign, ?string $lastMonth): void
    {
        $fee = $campaign->fees->last();

        if ($fee === null || $fee->to_month !== null) {
            return;
        }

        if ($lastMonth === null) {
            throw ValidationException::withMessages(['last_fee_month' => 'Choose the last month this KOL is paid for.']);
        }

        $this->fees->setEndMonth($fee, $lastMonth);
    }

    public function show(Request $request, Campaign $campaign): JsonResponse
    {
        [$range, $cumulative] = $this->scorecards($request);
        $campaign->load(['fees', 'promoCodes' => fn ($q) => $q->withCount('redemptions')->orderBy('id'), 'affiliate']);
        $month = Carbon::now(MalaysiaTime::TIMEZONE)->format('Y-m');
        $origin = $campaign->affiliate->canonicalOrigin();

        return response()->json([
            ...$this->summary($campaign),
            'fees' => $campaign->fees->map(fn (CampaignFee $f) => [
                'id' => $f->id,
                'monthly_fee_sen' => $f->monthly_fee_sen,
                'revenue_share_bp' => $f->revenue_share_bp,
                'revenue_share_cap_sen' => $f->revenue_share_cap_sen,
                'from_month' => $f->from_month->format('Y-m'),
                'to_month' => $f->to_month?->format('Y-m'),
            ]),
            'balance' => [
                'month' => $month,
                'accrued_sen' => $this->fees->accruedThroughSen($campaign, $month),
                'paid_sen' => $this->fees->paidThroughSen($campaign, Carbon::now(MalaysiaTime::TIMEZONE)->endOfMonth()),
                'balance_sen' => $this->fees->balanceSen($campaign, $month),
                // V28: this month's share so far, live until the close freezes it.
                'this_month' => collect($this->fees->monthFigures($campaign, $month))->only(['sales_sen', 'share_sen', 'limited_by', 'payable_sen']),
            ],
            // V30: one per closed month; a voided one was replaced by a re-close and stays for audit.
            'statements' => CampaignMonthStatement::query()->where('campaign_id', $campaign->id)
                ->get(['id', 'period_month', 'sales_sen', 'share_sen', 'payable_sen', 'limited_by', 'voided_at', DB::raw((DB::connection()->getDriverName() === 'sqlite' ? 'json_array_length' : 'JSON_LENGTH').'(`lines`) as orders')])
                // Sorted here: MySQL sorts the whole `lines` along and a big KOL's runs out of sort memory (1038).
                ->sortByDesc(fn (CampaignMonthStatement $s) => [$s->period_month->format('Y-m'), $s->id])->values()
                ->map(fn (CampaignMonthStatement $s) => [
                    'id' => $s->id,
                    'month' => $s->period_month->format('Y-m'),
                    'sales_sen' => $s->sales_sen,
                    'share_sen' => $s->share_sen,
                    'payable_sen' => $s->payable_sen,
                    'limited_by' => $s->limited_by,
                    'orders' => (int) $s->getAttribute('orders'),
                    'voided' => $s->voided_at !== null,
                ]),
            'codes' => $campaign->promoCodes->map(fn (PromoCode $p) => [
                'id' => $p->id,
                'code' => $p->code,
                'discount_percent' => (float) $p->discount_percent,
                'max_discount_sen' => $p->max_discount_sen,
                'budget_sen' => $p->budget_sen,
                'used_sen' => $this->campaigns->usedSen($p),
                'is_active' => $p->is_active,
                'is_redeemable_now' => $p->isRedeemableNow(),
                'starts_at' => $p->starts_at?->toIso8601String(),
                'ends_at' => $p->ends_at?->toIso8601String(),
                // V17: the percentage is fixed once a redemption exists.
                'has_redemptions' => $p->redemptions_count > 0,
                'over_cap' => $p->redemptions()->where('over_cap', true)->exists(),
                'tracker_url' => $this->trackerUrl($origin, $p->code),
            ]),
            'range' => $range[$campaign->id],
            'cumulative' => $cumulative[$campaign->id],
            'verdict' => $this->verdict($campaign, $cumulative[$campaign->id], PlatformSettings::current()),
            'customers' => $this->campaignReport->campaignCustomers($campaign),
        ]);
    }

    /** V16: the storefront reads `promo`; the UTM tags are for GA4 only (2026-12-26 addendum). */
    private function trackerUrl(string $origin, string $code): string
    {
        return "{$origin}/?".http_build_query([
            'promo' => $code,
            'utm_source' => strtolower($code),
            'utm_medium' => 'affiliate',
            'utm_campaign' => 'kol',
        ]);
    }

    public function update(UpdateCampaignRequest $request, Campaign $campaign): JsonResponse
    {
        $data = $request->validated();

        if (array_key_exists('name', $data)) {
            $campaign->name = $data['name'];
        }

        DB::transaction(function () use ($campaign, $data) {
            if (($data['ended'] ?? false) && $campaign->ended_at === null) {
                $this->endFee($campaign, $data['last_fee_month'] ?? null);
            }

            if (array_key_exists('ended', $data)) {
                $campaign->ended_at = $data['ended'] ? ($campaign->ended_at ?? now()) : null;
            }

            $campaign->save();
        });

        return response()->json($this->summary($campaign->load('fees', 'promoCodes:id,campaign_id,code,is_active')));
    }

    /** ADR-118 V30 (Q13–Q15): the Sales Statement PDF of a closed month, rendered from the frozen row. */
    public function statementPdf(Request $request, CampaignMonthStatement $statement, AccountingTaskService $tasks): Response|JsonResponse
    {
        // ADR-083 2026-12-29 addendum, decision 15: a very long one is drawn in the background.
        if (count($statement->lines) > config('accounting.request_limits.statement_lines')) {
            return AccountingTaskController::accepted($tasks->request(AccountingTask::STATEMENT, ['statement_id' => $statement->id], $request->user()->id));
        }
        $pdf = CampaignStatementPdf::render($statement);

        return response($pdf['bytes'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$pdf['filename'].'"',
        ]);
    }

    public function storeFee(StoreCampaignFeeRequest $request, Campaign $campaign): JsonResponse
    {
        $data = $request->validated();
        $fee = $this->fees->addFee($campaign, $data['monthly_fee_sen'], $data['from_month'], $data['to_month'] ?? null, $request->user()->id, (int) ($data['revenue_share_bp'] ?? 0), $data['revenue_share_cap_sen'] ?? null);

        return response()->json(['id' => $fee->id], 201);
    }

    public function updateFee(UpdateCampaignFeeRequest $request, CampaignFee $campaignFee): JsonResponse
    {
        $this->fees->setEndMonth($campaignFee, $request->validated('to_month'));

        return response()->json(['id' => $campaignFee->id]);
    }

    public function storeCode(StorePromoCodeRequest $request, Campaign $campaign): JsonResponse
    {
        $data = $request->validated();
        $this->assertWindow($data['starts_at'] ?? null, $data['ends_at'] ?? null);

        $code = $campaign->promoCodes()->create([...$data, 'is_active' => $data['is_active'] ?? true]);

        return response()->json(['id' => $code->id, 'code' => $code->code], 201);
    }

    public function updateCode(UpdatePromoCodeRequest $request, PromoCode $promoCode): JsonResponse
    {
        // ADR-158 decision 23: an event promo's budget is checked against the affiliate's balance, on its own route.
        abort_if($promoCode->campaign->isEvent(), 404);

        $data = $request->validated();

        // V17: a new offer is a new code, so the scorecard never mixes two offers.
        if (array_key_exists('discount_percent', $data)
            && (float) $data['discount_percent'] !== (float) $promoCode->discount_percent
            && $promoCode->redemptions()->exists()) {
            throw ValidationException::withMessages(['discount_percent' => ['This code has been redeemed, so its percentage is fixed. Create a new code for a new offer.']]);
        }

        $this->assertWindow(
            array_key_exists('starts_at', $data) ? $data['starts_at'] : $promoCode->starts_at?->toIso8601String(),
            array_key_exists('ends_at', $data) ? $data['ends_at'] : $promoCode->ends_at?->toIso8601String(),
        );

        $promoCode->update($data);

        return response()->json(['id' => $promoCode->id]);
    }

    /** V10: the packages this percentage (and per-order cap) would refuse under the margin floor. */
    public function marginCheck(CampaignMarginCheckRequest $request, PromoPackageCheck $check): JsonResponse
    {
        $probe = new PromoCode($request->safe(['discount_percent', 'max_discount_sen']));

        $rejected = $check->run(Affiliate::primary(), $probe)
            ->whereNull('quote')
            ->map(fn (array $row) => ['package_id' => $row['package']->id, 'game_name' => $row['package']->game->name, 'package_name' => $row['package']->name, 'price_sen' => $row['price_sen']])
            ->values();

        return response()->json(['rejected' => $rejected]);
    }

    public function updateSettings(UpdateCampaignSettingsRequest $request): JsonResponse
    {
        if ($request->has('campaign_min_margin_percent')) {
            $this->fees->assertFloorAllows((float) $request->validated('campaign_min_margin_percent'));
        }

        $settings = PlatformSettings::current();
        $settings->update($request->validated());

        return response()->json($this->settings($settings->fresh()));
    }

    /** @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>} */
    private function scorecards(Request $request): array
    {
        $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d']]);
        [$from, $toExclusive] = $this->reports->dateRangeFromDates($request->query('from'), $request->query('to'));

        return [$this->campaignReport->campaignBreakdown($from, $toExclusive), $this->campaignReport->campaignBreakdown(null, null)];
    }

    /** @return array<string, mixed> */
    private function summary(Campaign $campaign): array
    {
        return [
            'id' => $campaign->id,
            'name' => $campaign->name,
            'ended_at' => $campaign->ended_at?->toIso8601String(),
            'started_month' => $campaign->fees->first()?->from_month->format('Y-m'),
            // V31: the deal, not an amount (a share isn't known until the month ends).
            'terms' => $this->fees->termsFor($campaign, Carbon::now(MalaysiaTime::TIMEZONE)->format('Y-m')),
            'codes' => $campaign->promoCodes->pluck('code'),
        ];
    }

    /**
     * The founder's rule (PR 4): no verdict until a target CAC and a trial
     * length are set; during the trial, which month it is; after it, the
     * cumulative CAC against the target. No qualified customer after the
     * trial is above target.
     *
     * @return array{status: string, month?: int, of?: int}|null
     */
    private function verdict(Campaign $campaign, array $cumulative, PlatformSettings $settings): ?array
    {
        $first = $campaign->fees->first()?->from_month;

        if ($settings->campaign_target_cac_sen === null || $settings->campaign_trial_months === null || $first === null) {
            return null;
        }

        $now = Carbon::now(MalaysiaTime::TIMEZONE);
        $month = ($now->year * 12 + $now->month) - ($first->year * 12 + $first->month) + 1;

        if ($month <= $settings->campaign_trial_months) {
            return ['status' => 'in_trial', 'month' => max(1, $month), 'of' => $settings->campaign_trial_months];
        }

        $cac = $cumulative['cac_sen'];

        return ['status' => $cac !== null && $cac <= $settings->campaign_target_cac_sen ? 'worth_keeping' : 'above_target'];
    }

    /** @return array<string, mixed> */
    private function settings(PlatformSettings $settings): array
    {
        return [
            'campaign_min_margin_percent' => (float) $settings->campaign_min_margin_percent,
            'campaign_qualified_min_sen' => $settings->campaign_qualified_min_sen,
            'campaign_target_cac_sen' => $settings->campaign_target_cac_sen,
            'campaign_trial_months' => $settings->campaign_trial_months,
        ];
    }

    private function assertWindow(?string $startsAt, ?string $endsAt): void
    {
        if ($startsAt !== null && $endsAt !== null && Carbon::parse($endsAt)->lte(Carbon::parse($startsAt))) {
            throw ValidationException::withMessages(['ends_at' => ['The end must be after the start.']]);
        }
    }
}
