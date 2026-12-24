<?php

namespace App\Http\Controllers\Clipper;

use App\Http\Controllers\Controller;
use App\Models\Clip;
use App\Models\Clipper;
use App\Services\Clip\ClipCreditService;
use App\Services\Clip\ClipRow;
use App\Services\Clipper\ClipperCampaignService;
use App\Services\Clipper\ClipperOverviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ADR-148 PR 8 (G1, G2): the clipper's Overview and the campaigns marketplace. Every figure is
 * computed on the server; the pages only render.
 */
class ClipperHomeController extends Controller
{
    public function __construct(
        private readonly ClipperCampaignService $campaigns,
        private readonly ClipperOverviewService $overview,
    ) {}

    /** The landing page's "open campaigns": Open and Almost full only, at most 4 (no sign-in). */
    public function openCampaigns(): JsonResponse
    {
        return response()->json(['campaigns' => $this->campaigns->marketplace(publicOnly: true, limit: 4)]);
    }

    /** P1: the public campaign list, every campaign a clipper would see (no sign-in). */
    public function browseCampaigns(): JsonResponse
    {
        return response()->json(['campaigns' => $this->campaigns->marketplace()]);
    }

    /** P2, P3: one campaign's public page, without its source links (no sign-in). */
    public function browseCampaign(int $campaign): JsonResponse
    {
        return response()->json(['campaign' => $this->campaigns->publicDetail($campaign) ?? abort(404)]);
    }

    public function campaigns(Request $request): JsonResponse
    {
        return response()->json(['campaigns' => $this->campaigns->marketplace($this->clipper($request)->id)]);
    }

    public function campaign(Request $request, int $campaign, ClipCreditService $credits): JsonResponse
    {
        $clipper = $this->clipper($request);
        $detail = $this->campaigns->detail($campaign, $clipper->id);
        abort_if($detail === null, 404);

        $clips = Clip::query()->where('clipper_id', $clipper->id)->where('campaign_id', $campaign)->with(ClipRow::WITH)->orderByDesc('id')->get();
        $earned = $credits->netCreditedByClip($clips->pluck('id')->all());

        return response()->json([
            'campaign' => $detail,
            'your_clips' => $clips->map(fn (Clip $c) => ClipRow::present($c, $earned[$c->id] ?? 0))->values(),
        ]);
    }

    public function overview(Request $request): JsonResponse
    {
        return response()->json($this->overview->overview($this->clipper($request)));
    }

    private function clipper(Request $request): Clipper
    {
        return Clipper::query()->findOrFail($request->user()->owner_id);
    }
}
