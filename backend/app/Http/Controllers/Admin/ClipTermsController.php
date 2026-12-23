<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Clip\StoreClipKolOkRequest;
use App\Http\Requests\Clip\UpdateClipTermsRequest;
use App\Models\Campaign;
use App\Models\CampaignClipKolOk;
use App\Services\Clip\ClipTermsService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * ADR-148 PR 3, decision 44, S22: the clip terms card on the admin campaign page. Its own
 * controller so CampaignController stays about KOL fees and codes.
 */
class ClipTermsController extends Controller
{
    public function __construct(private readonly ClipTermsService $clipTerms) {}

    public function show(Campaign $campaign): JsonResponse
    {
        return response()->json($this->payload($campaign));
    }

    public function update(UpdateClipTermsRequest $request, Campaign $campaign): JsonResponse
    {
        $this->clipTerms->save($campaign, $request->validated(), $request->user());

        return response()->json($this->payload($campaign));
    }

    public function storeKolOk(StoreClipKolOkRequest $request, Campaign $campaign): JsonResponse
    {
        $ok = $this->clipTerms->addKolOk($campaign, $request->file('file'), $request->validated('ok_on'), $request->user());

        return response()->json(['id' => $ok->id], 201);
    }

    public function downloadKolOk(Campaign $campaign, CampaignClipKolOk $kolOk): StreamedResponse
    {
        abort_unless($kolOk->campaign_id === $campaign->id, 404);

        return $this->clipTerms->downloadKolOk($kolOk);
    }

    /** @return array<string, mixed> */
    private function payload(Campaign $campaign): array
    {
        $campaign->refresh()->load(['clipTerms', 'clipKolOks.uploader:id,name']);
        $terms = $campaign->clipTerms;

        return [
            'terms' => $terms === null ? null : [
                ...$terms->only(['title', 'kol_name', 'cover_image_url', 'brief', 'must_include', 'source_links', 'hashtags', 'platforms', 'budget_sen', 'rate_per_1k_sen', 'min_views', 'max_per_clip_sen', 'is_open']),
                'used_sen' => $this->clipTerms->usedSen($terms),
                'updated_at' => $terms->updated_at?->toISOString(),
            ],
            'accepting_clips' => $this->clipTerms->acceptingClips($terms, $campaign),
            'campaign_ended' => $campaign->hasEnded(),
            'kol_oks' => $campaign->clipKolOks->map(fn (CampaignClipKolOk $ok) => [
                'id' => $ok->id,
                'original_name' => $ok->original_name,
                'ok_on' => $ok->ok_on->toDateString(),
                'uploaded_by' => $ok->uploader?->name,
                'uploaded_at' => $ok->created_at?->toISOString(),
            ]),
            'defaults' => $this->clipTerms->formDefaults(),
            'rate_range_sen' => [ClipTermsService::MIN_RATE_SEN, ClipTermsService::MAX_RATE_SEN],
        ];
    }
}
