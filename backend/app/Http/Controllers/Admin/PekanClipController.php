<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\PekanClip\ListClipsRequest;
use App\Http\Requests\PekanClip\MarkTestClipperRequest;
use App\Http\Requests\PekanClip\SuspendClipperRequest;
use App\Http\Requests\PekanClip\UpdatePekanClipSettingsRequest;
use App\Models\BudgetEnvelope;
use App\Models\Clip;
use App\Models\Clipper;
use App\Models\PlatformSettings;
use App\Services\Clip\ClipCreditService;
use App\Services\Clip\ClipView;
use App\Services\Clipper\ClipperAccountService;
use App\Services\Clipper\ClipperPayoutService;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Support\MalaysiaTime;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ADR-148 W10: the PekanClip panel's own endpoints: every clip, the clippers, the monthly payout
 * worklist and the settings. The review queue (ClipReviewController) and the payout tickets
 * (WithdrawalController, owner-neutral) keep their routes. Roles are set on the routes: any
 * admin reads; suspending, restoring, spot checks and settings are super admin.
 */
class PekanClipController extends Controller
{
    public function __construct(private readonly ClipCreditService $credits) {}

    public function clips(ListClipsRequest $request): JsonResponse
    {
        $page = Clip::query()
            ->when($request->validated('campaign_id'), fn ($q, $id) => $q->where('campaign_id', $id))
            ->when($request->validated('clipper_id'), fn ($q, $id) => $q->where('clipper_id', $id))
            ->with(['clipper:id,display_name,country', 'platformAccount:id,display_name', 'reviews', 'campaign.clipTerms:id,campaign_id,title'])
            ->orderByDesc('id')->paginate(50);
        $earned = $this->credits->netCreditedByClip($page->getCollection()->pluck('id')->all());

        return response()->json([
            'data' => $page->getCollection()->map(fn (Clip $clip) => [
                'id' => $clip->id,
                'campaign' => ['id' => $clip->campaign_id, 'title' => $clip->campaign->clipTerms?->title],
                'clipper' => ['id' => $clip->clipper_id, 'display_name' => $clip->clipper->display_name, 'country' => $clip->clipper->country],
                'platform' => $clip->platform,
                'account' => $clip->platformAccount->display_name,
                'video_url' => $clip->video_url,
                'rate_per_1k_sen' => $clip->rate_per_1k_sen,
                'counted_views' => $clip->counted_views,
                'min_views' => $clip->min_views,
                'max_per_clip_sen' => $clip->max_per_clip_sen,
                'earned_sen' => $earned[$clip->id] ?? 0,
                'submitted_at' => $clip->submitted_at->toISOString(),
                'last_checked_at' => $clip->last_checked_at?->toISOString(),
                ...ClipView::of($clip),
            ])->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /** Decision 11, K8: an admin puts any live clip in the queue (a spot check). */
    public function sendToReview(Clip $clip): JsonResponse
    {
        $this->credits->sendToReview($clip->id);

        return response()->json(['queued' => true]);
    }

    /** Decision 34, S12, K7: an unavailable clip back, within the budget left. */
    public function restore(Request $request, Clip $clip): JsonResponse
    {
        $this->credits->restore($clip->id, $request->user());

        return response()->json(['restored' => true]);
    }

    /** Decision 44, W10: the clippers with their money and payout readiness. */
    public function clippers(Request $request, LedgerService $ledger, ClipperPayoutService $payouts): JsonResponse
    {
        $page = Clipper::query()->with('login:id,owner_id,owner_type,email')->withCount('clips')->orderByDesc('id')->paginate(50);
        $ids = $page->getCollection()->pluck('id')->all();
        $balances = $ledger->balances(LedgerOwnerType::Clipper, $ids);
        $month = CarbonImmutable::now()->setTimezone(MalaysiaTime::TIMEZONE)->startOfMonth();

        return response()->json([
            'data' => $page->getCollection()->map(fn (Clipper $c) => [
                'id' => $c->id,
                'display_name' => $c->display_name,
                'email' => $c->login?->email,
                'country' => $c->country,
                'language' => $c->language,
                'status' => $c->status->value,
                'status_reason' => $c->status_reason,
                'is_test' => $c->is_test,
                'joined_at' => $c->created_at->toISOString(),
                'clips' => $c->clips_count,
                'balance_sen' => $balances[$c->id] ?? 0,
                'held_for_review_sen' => ($balances[$c->id] ?? 0) === 0 ? 0 : $payouts->amounts($c->id, $month)['reserve_now'],
                'bank_set' => $c->hasBankDetails(),
                'bank_country' => $c->bank_country,
            ])->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function suspend(SuspendClipperRequest $request, Clipper $clipper, ClipperAccountService $accounts): JsonResponse
    {
        $accounts->suspend($clipper, $request->validated('reason'));

        return response()->json(['status' => $clipper->refresh()->status->value]);
    }

    /** Terms §9, TikTok's grant: the clipper asked to close; their platform data goes at once. */
    public function close(SuspendClipperRequest $request, Clipper $clipper, ClipperAccountService $accounts): JsonResponse
    {
        $accounts->close($clipper, $request->validated('reason'));

        return response()->json(['status' => $clipper->refresh()->status->value]);
    }

    /** Y10: a test clipper reaches a platform before it opens. */
    public function markTest(MarkTestClipperRequest $request, Clipper $clipper, ClipperAccountService $accounts): JsonResponse
    {
        $accounts->markTest($clipper, $request->validated('is_test'));

        return response()->json(['is_test' => $clipper->is_test]);
    }

    public function reactivate(Clipper $clipper, ClipperAccountService $accounts): JsonResponse
    {
        $accounts->reactivate($clipper);

        return response()->json(['status' => $clipper->refresh()->status->value]);
    }

    /** Decision 38, W12: who got no ticket this month and why, and stale Pending tickets. */
    public function payoutRun(ClipperPayoutService $payouts): JsonResponse
    {
        return response()->json($payouts->worklist());
    }

    public function settings(): JsonResponse
    {
        return response()->json($this->settingsPayload(PlatformSettings::current()));
    }

    public function updateSettings(UpdatePekanClipSettingsRequest $request): JsonResponse
    {
        $settings = PlatformSettings::current();
        $settings->update($request->validated());

        return response()->json($this->settingsPayload($settings->fresh()));
    }

    /** @return array<string, mixed> */
    private function settingsPayload(PlatformSettings $s): array
    {
        return [
            ...$s->only([
                'clipper_signups_open', 'clip_youtube_open', 'clip_review_first_n', 'clip_review_sample_percent', 'clip_review_earnings_sen', 'clip_spike_hold_sen', 'clip_spike_like_pass_bp',
                'clip_payout_min_my_sen', 'clip_payout_min_foreign_sen', 'clip_tt_fee_sen', 'clip_payout_envelope_id',
            ]),
            'envelopes' => BudgetEnvelope::query()->where('is_active', true)->orderBy('id')->get(['id', 'name']),
        ];
    }
}
