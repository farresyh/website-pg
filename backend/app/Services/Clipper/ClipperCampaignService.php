<?php

namespace App\Services\Clipper;

use App\Models\CampaignClipTerms;
use App\Models\Clip;
use App\Services\Clip\ClipTermsService;
use Illuminate\Support\Collection;

/**
 * ADR-148 G1, F7, T19: campaigns as a clipper sees them. Only the clip terms reach the clipper:
 * never the KOL fee, sales, profit or anything from the campaign's statements.
 *
 * Status: Open, Almost full (80% or more used) or Budget full; a closed or ended campaign is
 * left out of the marketplace. Open campaigns first, then the most budget left.
 *
 * ponytail: `usedSen()` is one query per campaign; fine for a dozen campaigns, batch it if the
 * marketplace ever lists hundreds.
 */
final class ClipperCampaignService
{
    public const ALMOST_FULL_PERCENT = 80;

    public function __construct(private readonly ClipTermsService $terms) {}

    /**
     * @param  bool  $publicOnly  the landing page: Open and Almost full only, at most `$limit`
     * @return list<array<string, mixed>>
     */
    public function marketplace(?int $clipperId = null, bool $publicOnly = false, ?int $limit = null): array
    {
        $cards = CampaignClipTerms::query()->where('is_open', true)->with('campaign')->get()
            ->filter(fn (CampaignClipTerms $t) => $t->campaign !== null && ! $t->campaign->hasEnded())
            ->map(fn (CampaignClipTerms $t) => $this->card($t))
            ->when($publicOnly, fn (Collection $c) => $c->where('status', '!=', 'budget_full'))
            ->sortBy([fn ($a, $b) => ($a['status'] === 'budget_full') <=> ($b['status'] === 'budget_full'), ['budget_left_sen', 'desc']])
            ->values();

        if ($clipperId !== null) {
            $mine = $this->clipCounts($clipperId);
            $cards = $cards->map(fn (array $c) => [...$c, 'your_clips' => $mine[$c['id']] ?? 0]);
        }

        return ($limit === null ? $cards : $cards->take($limit))->values()->all();
    }

    /**
     * P1–P3: one listed campaign for a visitor who is not signed in; null once it is closed or
     * ended. Never the source links, only how many there are: those open after sign-in.
     *
     * @return array<string, mixed>|null
     */
    public function publicDetail(int $campaignId): ?array
    {
        $terms = CampaignClipTerms::query()->where('campaign_id', $campaignId)->where('is_open', true)->with('campaign')->first();
        if ($terms?->campaign === null || $terms->campaign->hasEnded()) {
            return null;
        }

        return [
            ...$this->card($terms),
            'brief' => $terms->brief,
            'must_include' => $terms->must_include,
            'source_count' => count($terms->source_links ?? []),
        ];
    }

    /** One campaign with its brief; null when the clipper may not see it (never opened, or neither open nor theirs). */
    public function detail(int $campaignId, int $clipperId): ?array
    {
        $terms = CampaignClipTerms::query()->where('campaign_id', $campaignId)->with('campaign')->first();
        $hasClips = Clip::query()->where('clipper_id', $clipperId)->where('campaign_id', $campaignId)->exists();
        if ($terms === null || $terms->campaign === null || ($terms->opened_at === null && ! $hasClips) || (! $terms->is_open && ! $hasClips)) {
            return null;
        }

        return [
            ...$this->card($terms),
            'brief' => $terms->brief,
            'must_include' => $terms->must_include,
            'source_links' => $terms->source_links,
            'your_clips' => $this->clipCounts($clipperId)[$campaignId] ?? 0,
        ];
    }

    /** @return array<string, mixed> */
    public function card(CampaignClipTerms $terms): array
    {
        $used = $this->terms->usedSen($terms);
        $left = max(0, $terms->budget_sen - $used);
        $usedPercent = $terms->budget_sen > 0 ? min(100, intdiv($used * 100, $terms->budget_sen)) : 100;
        $accepting = $this->terms->acceptingClips($terms, $terms->campaign);

        return [
            'id' => $terms->campaign_id,
            'title' => $terms->title,
            'kol_name' => $terms->kol_name,
            'cover_image_url' => $terms->cover_image_url,
            'hashtags' => $terms->hashtags,
            'platforms' => $terms->platforms,
            'rate_per_1k_sen' => $terms->rate_per_1k_sen,
            'min_views' => $terms->min_views,
            'max_per_clip_sen' => $terms->max_per_clip_sen,
            'budget_sen' => $terms->budget_sen,
            'budget_left_sen' => $left,
            'budget_used_percent' => $usedPercent,
            'status' => match (true) {
                ! $accepting && $terms->is_open && $left === 0 => 'budget_full',
                ! $accepting => 'closed',
                $usedPercent >= self::ALMOST_FULL_PERCENT => 'almost_full',
                default => 'open',
            },
        ];
    }

    /** @return array<int, int> campaign id => this clipper's clips there */
    private function clipCounts(int $clipperId): array
    {
        return Clip::query()->where('clipper_id', $clipperId)->groupBy('campaign_id')
            ->selectRaw('campaign_id, COUNT(*) as n')->pluck('n', 'campaign_id')->map(fn ($n) => (int) $n)->all();
    }
}
