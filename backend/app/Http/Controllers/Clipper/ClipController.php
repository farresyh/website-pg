<?php

namespace App\Http\Controllers\Clipper;

use App\Http\Controllers\Controller;
use App\Http\Requests\Clip\SubmitClipRequest;
use App\Models\AffiliateUser;
use App\Models\Campaign;
use App\Models\Clip;
use App\Models\Clipper;
use App\Services\Clip\ClipSubmissionService;
use App\Services\Clip\ClipView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** ADR-148 PR 4: a clipper submits a clip and lists their own. Never shows another clipper's clip. */
class ClipController extends Controller
{
    public function __construct(private readonly ClipSubmissionService $submissions) {}

    public function index(Request $request): JsonResponse
    {
        $page = Clip::query()->where('clipper_id', $this->clipper($request)->id)
            ->with(['campaign.clipTerms:id,campaign_id,title', 'platformAccount:id,display_name', 'reviews'])
            ->orderByDesc('id')->paginate(25);

        return response()->json([
            'data' => $page->getCollection()->map(fn (Clip $clip) => $this->present($clip))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function store(SubmitClipRequest $request): JsonResponse
    {
        $clip = $this->submissions->submit(
            $this->clipper($request),
            Campaign::query()->findOrFail($request->validated('campaign_id')),
            $request->validated('link'),
            declared: true, // the FormRequest accepted all three ticks
        );

        return response()->json(['clip' => $this->present($clip->load(['campaign.clipTerms:id,campaign_id,title', 'platformAccount:id,display_name', 'reviews']))], 201);
    }

    /** @return array<string, mixed> */
    private function present(Clip $clip): array
    {
        return [
            'id' => $clip->id,
            'campaign' => ['id' => $clip->campaign_id, 'title' => $clip->campaign->clipTerms?->title],
            'platform' => $clip->platform,
            'account' => $clip->platformAccount->display_name,
            'video_url' => $clip->video_url,
            'submitted_at' => $clip->submitted_at->toISOString(),
            'tracking_ends_at' => $clip->tracking_ends_at->toISOString(),
            ...ClipView::of($clip),
        ];
    }

    private function clipper(Request $request): Clipper
    {
        /** @var AffiliateUser $user */
        $user = $request->user();

        return Clipper::query()->findOrFail($user->owner_id);
    }
}
