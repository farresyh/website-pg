<?php

namespace App\Http\Controllers\Clipper;

use App\Http\Controllers\Controller;
use App\Http\Requests\Clip\ListClipsRequest;
use App\Http\Requests\Clip\SubmitClipRequest;
use App\Models\AffiliateUser;
use App\Models\Campaign;
use App\Models\Clip;
use App\Models\Clipper;
use App\Services\Clip\ClipCreditService;
use App\Services\Clip\ClipRow;
use App\Services\Clip\ClipSubmissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** ADR-148 PR 4: a clipper submits a clip and lists their own. Never shows another clipper's clip. */
class ClipController extends Controller
{
    public function __construct(
        private readonly ClipSubmissionService $submissions,
        private readonly ClipCreditService $credits,
    ) {}

    /**
     * G6: My clips as designed. The tab (status), platform, campaign search and sort are applied
     * on the server; every tab shows its count. Held counts under In review (F4).
     */
    public function index(ListClipsRequest $request): JsonResponse
    {
        $clipper = $this->clipper($request);
        $filters = $request->validated();
        $all = Clip::query()->where('clipper_id', $clipper->id)
            ->when($filters['platform'] ?? null, fn ($q, $p) => $q->where('platform', $p))
            ->when($filters['q'] ?? null, fn ($q, $term) => $q->whereHas('campaign.clipTerms', fn ($t) => $t->where('title', 'like', '%'.str_replace(['%', '_'], ['\\%', '\\_'], $term).'%')))
            ->with(ClipRow::WITH)->get();

        $earned = $this->credits->netCreditedByClip($all->pluck('id')->all());
        $rows = $all->map(fn (Clip $clip) => ClipRow::present($clip, $earned[$clip->id] ?? 0));
        $tabOf = fn (array $row) => match ($row['status']) {
            'held' => 'in_review',
            'rejected' => 'unavailable',
            default => $row['status'],
        };
        $counts = ['all' => $rows->count(), ...collect(['counting', 'in_review', 'final', 'unavailable'])
            ->mapWithKeys(fn ($tab) => [$tab => $rows->filter(fn ($r) => $tabOf($r) === $tab)->count()])->all()];

        $tab = $filters['tab'] ?? 'all';
        $rows = $rows->when($tab !== 'all', fn ($r) => $r->filter(fn ($row) => $tabOf($row) === $tab));
        $rows = match ($filters['sort'] ?? 'newest') {
            'views' => $rows->sortByDesc(fn ($r) => $r['counted_views'] ?? -1),
            'earned' => $rows->sortByDesc('earned_sen'),
            default => $rows->sortByDesc('id'),
        };

        // ponytail: filtered in memory over the clipper's own clips (dozens); paginate in SQL if one clipper ever has thousands.
        return response()->json([
            'data' => $rows->values(),
            'counts' => $counts,
            // V5: the platforms this clipper has clips on, whatever the filters; one needs no filter.
            'platforms' => Clip::query()->where('clipper_id', $clipper->id)->distinct()->orderBy('platform')->pluck('platform'),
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

        return response()->json(['clip' => ClipRow::present($clip->refresh()->load(ClipRow::WITH), 0)], 201);
    }

    private function clipper(Request $request): Clipper
    {
        /** @var AffiliateUser $user */
        $user = $request->user();

        return Clipper::query()->findOrFail($user->owner_id);
    }
}
