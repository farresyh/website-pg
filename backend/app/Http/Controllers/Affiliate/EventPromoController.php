<?php

namespace App\Http\Controllers\Affiliate;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\EventPromo;
use App\Services\Affiliate\AffiliateFunds;
use App\Services\Report\EventPromoReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ADR-158 decision 15: the promos the affiliate's own balance pays for, and
 * what of that balance is free. Read only: an admin makes them. Never the
 * platform's profit. An owned brand's promos are ours to pay, so not here.
 */
class EventPromoController extends Controller
{
    public function index(Request $request, EventPromoReport $report, AffiliateFunds $funds): JsonResponse
    {
        $affiliate = $request->user()->affiliateOwner();
        $promos = EventPromo::query()
            ->where('affiliate_id', $affiliate->id)
            ->where('funded_by', Campaign::FUNDED_BY_AFFILIATE)
            ->with('code')->orderByDesc('id')->get();
        $figures = $report->figures($promos);

        return response()->json([
            'available_sen' => max(0, $funds->availableSen($affiliate->id)),
            'held_sen' => array_sum(array_column($figures, 'held_sen')),
            'promos' => $promos->map(fn (EventPromo $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'code' => $p->code->code,
                'discount_percent' => (float) $p->code->discount_percent,
                'starts_at' => $p->code->starts_at->toIso8601String(),
                // An early end is the real one.
                'ends_at' => $p->code->ends_at->min($p->ended_at ?? $p->code->ends_at)->toIso8601String(),
                'budget_sen' => $p->code->budget_sen,
                'status' => $figures[$p->id]['status'],
                'used_sen' => $figures[$p->id]['used_sen'],
                'held_sen' => $figures[$p->id]['held_sen'],
                'orders' => $figures[$p->id]['orders'],
                'sales_sen' => $figures[$p->id]['sales_sen'],
                'earned_sen' => $figures[$p->id]['affiliate_profit_sen'],
            ]),
        ]);
    }
}
