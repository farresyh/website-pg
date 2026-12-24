<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Clip\DecideClipReviewRequest;
use App\Models\Clip;
use App\Models\ClipReview;
use App\Services\Clip\ClipReviewService;
use App\Services\Clip\ClipView;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** ADR-148 decisions 12, 30, 44: the admin clip review queue (the /orders pattern). */
class ClipReviewController extends Controller
{
    public function __construct(private readonly ClipReviewService $reviews) {}

    public function queue(): JsonResponse
    {
        $page = Clip::query()->whereNotNull('open_review_id')
            ->with(['openReview', 'reviews', 'latestSnapshot', 'clipper:id,display_name,country', 'campaign.clipTerms:id,campaign_id,title,hashtags', 'platformAccount:id,display_name'])
            ->withCount(['reviews as earlier_reviews_count' => fn ($q) => $q->whereNotNull('decided_at')])
            ->orderBy('open_review_id')->paginate(25);

        return response()->json([
            'data' => $page->getCollection()->map(fn (Clip $clip) => [
                'clip_id' => $clip->id,
                'review_id' => $clip->open_review_id,
                'reasons' => $clip->openReview?->reasons ?? [],
                'opened_at' => $clip->openReview?->opened_at?->toISOString(),
                'label_asked_at' => $clip->openReview?->label_asked_at?->toISOString(),
                'clipper' => ['id' => $clip->clipper_id, 'display_name' => $clip->clipper->display_name, 'country' => $clip->clipper->country],
                'campaign' => ['id' => $clip->campaign_id, 'title' => $clip->campaign->clipTerms?->title, 'hashtags' => $clip->campaign->clipTerms?->hashtags ?? []],
                'platform' => $clip->platform,
                'account' => $clip->platformAccount->display_name,
                'video_url' => $clip->video_url,
                'posted_at' => $clip->posted_at->toISOString(),
                'submitted_at' => $clip->submitted_at->toISOString(),
                'declared_at' => $clip->declared_at->toISOString(),
                'earlier_reviews' => $clip->earlier_reviews_count,
                // B4: the clip's own state, so an unavailable clip is not approved by mistake.
                'status' => ClipView::of($clip)['status'],
                'counted_views' => $clip->counted_views,
                // C6: the last check's counts, for review staff only (TikTok's grant); a risk
                // signal beside the public page, never shown to clippers.
                'latest_check' => $clip->latestSnapshot === null ? null : [
                    'checked_at' => $clip->latestSnapshot->checked_at->toISOString(),
                    'views' => $clip->latestSnapshot->views,
                    'likes' => $clip->latestSnapshot->likes,
                    'comments' => $clip->latestSnapshot->comments,
                ],
            ])->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function decide(DecideClipReviewRequest $request, Clip $clip): JsonResponse
    {
        $review = $this->reviews->decide(
            $clip,
            $request->user(),
            $request->validated('decision') === 'approve',
            $request->validated('reject_reason'),
            $request->boolean('disclosure_label_seen'),
            $request->file('screenshot'),
        );

        return response()->json(['review_id' => $review->id, 'decision' => $review->decision]);
    }

    public function askLabel(Clip $clip): JsonResponse
    {
        $this->reviews->askLabel($clip);

        return response()->json(['asked' => true]);
    }

    public function screenshot(ClipReview $review): StreamedResponse
    {
        abort_if($review->screenshot_path === null, 404);
        $extension = pathinfo($review->screenshot_path, PATHINFO_EXTENSION);

        return Storage::disk(config('filesystems.accounting_disk'))->download($review->screenshot_path, "clip-{$review->clip_id}-review-{$review->id}.{$extension}");
    }
}
