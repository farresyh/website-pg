<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\EventPromo\EventPromoCheckRequest;
use App\Http\Requests\EventPromo\StoreEventPromoRequest;
use App\Http\Requests\EventPromo\UpdateEventPromoRequest;
use App\Models\Affiliate;
use App\Models\Campaign;
use App\Models\EventPromo;
use App\Models\PromoCode;
use App\Models\PromoCodeRedemption;
use App\Services\Affiliate\AffiliateFunds;
use App\Services\Campaign\EventPromoService;
use App\Services\Campaign\PromoPackageCheck;
use App\Services\Report\EventPromoReport;
use Illuminate\Http\JsonResponse;

/**
 * ADR-158: the Event promos tab of the admin Campaigns page. Money rules
 * live in EventPromoService (who pays, the hold) and CampaignService (the
 * discount); the figures are EventPromoReport's. Super admin only.
 */
class EventPromoController extends Controller
{
    public function __construct(
        private readonly EventPromoService $promos,
        private readonly EventPromoReport $report,
    ) {}

    public function index(): JsonResponse
    {
        $promos = EventPromo::query()->with(['code', 'affiliate'])->orderByDesc('id')->get();
        $figures = $this->report->figures($promos);

        return response()->json([
            'promos' => $promos->map(fn (EventPromo $p) => [...$this->terms($p), ...$figures[$p->id]]),
            // The brands a new one can be made on.
            'brands' => Affiliate::query()->where('status', 'active')->orderByDesc('is_primary')->orderBy('business_name')->get()
                ->map(fn (Affiliate $a) => ['id' => $a->id, 'name' => $a->business_name, 'paid_by_affiliate' => EventPromoService::affiliatePays($a)]),
        ]);
    }

    public function store(StoreEventPromoRequest $request): JsonResponse
    {
        $data = $request->validated();
        $promo = $this->promos->create(Affiliate::query()->findOrFail($data['affiliate_id']), $data, $request->user()->id);

        return response()->json(['id' => $promo->id], 201);
    }

    public function show(EventPromo $eventPromo): JsonResponse
    {
        $figures = $this->report->figures($eventPromo->newCollection([$eventPromo]));
        $latest = 100;

        return response()->json([
            ...$this->terms($eventPromo),
            ...$figures[$eventPromo->id],
            'agreement_note' => $eventPromo->agreement_note,
            'has_redemptions' => $eventPromo->code->redemptions()->exists(),
            'share_url' => $this->shareUrl($eventPromo),
            'redemptions_shown' => $latest,
            'redemptions' => $eventPromo->code->redemptions()->with('order')->latest('id')->limit($latest)->get()
                ->map(fn (PromoCodeRedemption $r) => [
                    'id' => $r->id,
                    'order_id' => $r->order_id,
                    'order_number' => $r->order->order_number,
                    'created_at' => $r->created_at?->toIso8601String(),
                    'selling_price_sen' => (int) $r->order->selling_price,
                    'kept_sen' => $r->heldSen(),
                    'payment_status' => $r->order->payment_status->value,
                    'delivery_status' => $r->order->delivery_status->value,
                ]),
        ]);
    }

    public function update(UpdateEventPromoRequest $request, EventPromo $eventPromo): JsonResponse
    {
        return response()->json(['id' => $this->promos->update($eventPromo, $request->validated())->id]);
    }

    public function end(EventPromo $eventPromo): JsonResponse
    {
        return response()->json(['id' => $this->promos->end($eventPromo)->id]);
    }

    /**
     * Decision 11: before it is made, what the promo would do to every
     * package on the brand. An owned brand refuses what falls under the
     * margin floor; an affiliate is shown what it would earn or lose.
     */
    public function check(EventPromoCheckRequest $request, PromoPackageCheck $check, AffiliateFunds $funds): JsonResponse
    {
        $data = $request->validated();
        $brand = Affiliate::query()->findOrFail($data['affiliate_id']);
        $paidByAffiliate = EventPromoService::affiliatePays($brand);

        $probe = new PromoCode($request->safe(['discount_percent', 'max_discount_sen']));
        $probe->setRelation('campaign', (new Campaign)->forceFill([
            'kind' => Campaign::KIND_EVENT,
            'funded_by' => $paidByAffiliate ? Campaign::FUNDED_BY_AFFILIATE : Campaign::FUNDED_BY_PLATFORM,
        ]));

        $all = $check->run($brand, $probe);
        $rows = $all->where('price_sen', '>=', $data['min_order_sen'] ?? 0);
        $line = fn (array $row) => [
            'package_id' => $row['package']->id,
            'game_name' => $row['package']->game->name,
            'package_name' => $row['package']->name,
            'price_sen' => $row['price_sen'],
        ];
        $profits = $paidByAffiliate
            ? $rows->whereNotNull('quote')->map(fn (array $row) => [...$line($row), 'affiliate_profit_sen' => $row['quote']->pricing->affiliateProfitSen])
            : collect();

        return response()->json([
            'paid_by_affiliate' => $paidByAffiliate,
            'available_sen' => $paidByAffiliate ? $funds->availableSen($brand->id) : null,
            'packages' => $rows->count(),
            'below_minimum' => $all->count() - $rows->count(),
            'refused' => $rows->whereNull('quote')->map($line)->values(),
            'losing' => $profits->where('affiliate_profit_sen', '<', 0)->sortBy('affiliate_profit_sen')->values(),
            'lowest_profit_sen' => $profits->min('affiliate_profit_sen'),
            'highest_profit_sen' => $profits->max('affiliate_profit_sen'),
        ]);
    }

    /** @return array<string, mixed> */
    private function terms(EventPromo $promo): array
    {
        $code = $promo->code;

        return [
            'id' => $promo->id,
            'name' => $promo->name,
            'brand' => ['id' => $promo->affiliate_id, 'name' => $promo->affiliate->business_name],
            'paid_by_affiliate' => $promo->isPaidByAffiliate(),
            'code' => $code->code,
            'discount_percent' => (float) $code->discount_percent,
            'max_discount_sen' => $code->max_discount_sen,
            'min_order_sen' => $code->min_order_sen,
            'budget_sen' => $code->budget_sen,
            'starts_at' => $code->starts_at->toIso8601String(),
            'ends_at' => $code->ends_at->toIso8601String(),
            'ended_at' => $promo->ended_at?->toIso8601String(),
        ];
    }

    /** The brand's own shop only: with no live domain its origin falls back to ours, where the code is refused. */
    private function shareUrl(EventPromo $promo): ?string
    {
        $brand = $promo->affiliate;
        $origin = $brand->canonicalOrigin();

        return $brand->is_primary || $origin !== Affiliate::primary()->canonicalOrigin()
            ? $origin.'/?'.http_build_query(['promo' => $promo->code->code])
            : null;
    }
}
