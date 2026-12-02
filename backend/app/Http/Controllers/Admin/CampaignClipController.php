<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\Clip;
use App\Services\Clip\ClipCreditService;
use App\Services\Clip\ClipView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** ADR-148 decisions 11, 44, S12: a campaign's clips (views, credits, status), a spot check, and restoring one. */
class CampaignClipController extends Controller
{
    public function __construct(private readonly ClipCreditService $credits) {}

    public function index(Campaign $campaign): JsonResponse
    {
        $page = Clip::query()->where('campaign_id', $campaign->id)
            ->with(['clipper:id,display_name,country', 'platformAccount:id,display_name', 'reviews'])
            ->orderByDesc('id')->paginate(50);
        $earned = $this->credits->netCreditedByClip($page->getCollection()->pluck('id')->all());

        return response()->json([
            'data' => $page->getCollection()->map(fn (Clip $clip) => [
                'id' => $clip->id,
                'clipper' => ['id' => $clip->clipper_id, 'display_name' => $clip->clipper->display_name, 'country' => $clip->clipper->country],
                'platform' => $clip->platform,
                'account' => $clip->platformAccount->display_name,
                'video_url' => $clip->video_url,
                'rate_per_1k_sen' => $clip->rate_per_1k_sen,
                'counted_views' => $clip->counted_views,
                'earned_sen' => $earned[$clip->id] ?? 0,
                'submitted_at' => $clip->submitted_at->toISOString(),
                'last_checked_at' => $clip->last_checked_at?->toISOString(),
                ...ClipView::of($clip),
            ])->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function sendToReview(Clip $clip): JsonResponse
    {
        $this->credits->sendToReview($clip->id);

        return response()->json(['queued' => true]);
    }

    public function restore(Request $request, Clip $clip): JsonResponse
    {
        $this->credits->restore($clip->id, $request->user());

        return response()->json(['restored' => true]);
    }
}
