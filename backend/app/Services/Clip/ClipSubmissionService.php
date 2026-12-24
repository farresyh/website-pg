<?php

namespace App\Services\Clip;

use App\Models\Campaign;
use App\Models\CampaignClipTerms;
use App\Models\Clip;
use App\Models\Clipper;
use App\Models\ClipperPlatformAccount;
use App\Models\PlatformSettings;
use App\Services\Clip\Platform\ClipAccountNeedsReconnect;
use App\Services\Clip\Platform\ClipPlatformRegistry;
use App\Services\Clip\Platform\ClipPlatformUnavailable;
use App\Services\Clip\Platform\PlatformVideo;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Lottery;

/**
 * ADR-148 decision 30, F5, consent addendum C3/C4: the one writer of a new clip.
 *
 * Every automatic check is a hard refusal (a ClipRefused code the form shows); a submission
 * that fails one never becomes a clip. The platform is asked outside the transaction; the
 * write re-checks the campaign under the terms-row lock, then the clipper-row lock (lock
 * order: terms → clipper; credits in PR 5 take terms → ledger account, so no cycle).
 */
final class ClipSubmissionService
{
    public const TRACKING_DAYS = 30;

    /** Y5: the longest a YouTube Short can be. */
    public const MAX_SECONDS = 180;

    public function __construct(
        private readonly ClipPlatformRegistry $platforms,
        private readonly ClipTermsService $terms,
    ) {}

    /** @param  bool  $declared  the three required ticks (disclosure on, hashtag in caption, own public account; F5) */
    public function submit(Clipper $clipper, Campaign $campaign, string $link, bool $declared): Clip
    {
        if (! $declared) {
            throw new ClipRefused('not_declared', 'Tick all three to submit.');
        }

        $terms = $campaign->clipTerms;
        if (! $this->terms->acceptingClips($terms, $campaign)) {
            throw new ClipRefused('campaign_closed', 'This campaign is full or closed.');
        }

        $video = ClipVideoLink::resolve($link);
        if (! in_array($video->platform, $terms->platforms, true)) {
            throw new ClipRefused('platform_not_allowed', 'This campaign does not take clips from this platform.');
        }

        $hmac = ClipFingerprint::of($video->platform, $video->videoId);
        if (Clip::query()->where('video_hmac', $hmac)->exists()) {
            throw self::alreadySubmitted();
        }

        [$account, $found] = $this->findOwned($clipper, $video);
        $this->assertEligible($found, $terms);

        try {
            return DB::transaction(fn () => $this->write($clipper, $campaign, $account, $video, $hmac, $found));
        } catch (UniqueConstraintViolationException) {
            throw self::alreadySubmitted();
        }
    }

    /** @return array{0: ClipperPlatformAccount, 1: PlatformVideo} */
    private function findOwned(Clipper $clipper, ClipVideoLink $video): array
    {
        if (! $this->platforms->isOpen($video->platform, $clipper)) {
            throw new ClipRefused('platform_unavailable', 'This platform is not open for clips yet.');
        }

        $accounts = ClipperPlatformAccount::query()->connected()
            ->where('clipper_id', $clipper->id)->where('platform', $video->platform)->orderBy('id')->get();
        if ($accounts->isEmpty()) {
            throw new ClipRefused('no_connected_account', 'Connect this platform account first.');
        }

        $provider = $this->platforms->for($video->platform)
            ?? throw new ClipRefused('platform_unavailable', 'This platform is not open for clips yet.');

        // PR 7 (M3): an account whose tokens were refused is skipped; if the video was not found
        // on the others, the clipper is asked to reconnect rather than told it is not theirs.
        $needsReconnect = false;
        try {
            foreach ($accounts as $account) {
                if ($account->reauth_required_at !== null) {
                    $needsReconnect = true;

                    continue;
                }
                try {
                    $found = $provider->findVideo($account, $video->videoId);
                } catch (ClipAccountNeedsReconnect) {
                    $needsReconnect = true;

                    continue;
                }
                if ($found !== null) {
                    return [$account, $found];
                }
            }
        } catch (ClipPlatformUnavailable) {
            throw new ClipRefused('platform_unreachable', 'We could not reach the platform. Try again in a minute.');
        }

        if ($needsReconnect) {
            throw new ClipRefused('reconnect_required', 'Reconnect your account, then try again.');
        }

        throw new ClipRefused('not_your_video', 'This video is not from one of your connected accounts.');
    }

    private function assertEligible(PlatformVideo $found, CampaignClipTerms $terms): void
    {
        match (true) {
            ! $found->isPublic => throw new ClipRefused('video_private', 'This video is not public.'),
            // 0: a live stream, whose length is not known yet.
            $found->durationSeconds !== null && ($found->durationSeconds < 1 || $found->durationSeconds > self::MAX_SECONDS) => throw new ClipRefused('video_too_long', 'Only Shorts of up to 3 minutes count.'),
            $terms->opened_at === null || $found->postedAt->lt($terms->opened_at) => throw new ClipRefused('posted_before_open', 'This video was posted before the campaign opened.'),
            ! ClipHashtag::allPresent($found->caption, $terms->hashtags) => throw new ClipRefused('hashtag_missing', 'Put '.implode(' ', ClipHashtag::missing($found->caption, $terms->hashtags) ?: $terms->hashtags)." in the video's caption."),
            default => null,
        };
    }

    private function write(Clipper $clipper, Campaign $campaign, ClipperPlatformAccount $account, ClipVideoLink $video, string $hmac, PlatformVideo $found): Clip
    {
        $terms = CampaignClipTerms::query()->where('campaign_id', $campaign->id)->lockForUpdate()->firstOrFail();
        if (! $this->terms->acceptingClips($terms, $campaign->refresh())) {
            throw new ClipRefused('campaign_closed', 'This campaign is full or closed.');
        }
        Clipper::query()->lockForUpdate()->findOrFail($clipper->id);

        $now = CarbonImmutable::now();
        $clip = (new Clip)->forceFill([
            'clipper_id' => $clipper->id,
            'campaign_id' => $campaign->id,
            'clipper_platform_account_id' => $account->id,
            'platform' => $video->platform,
            'video_hmac' => $hmac,
            'video_id' => $video->videoId,
            'video_url' => $video->url,
            'posted_at' => $found->postedAt,
            'rate_per_1k_sen' => $terms->rate_per_1k_sen,
            'min_views' => $terms->min_views,
            'max_per_clip_sen' => $terms->max_per_clip_sen,
            'status' => ClipStatus::Tracking,
            'submitted_at' => $now,
            'tracking_ends_at' => $now->addDays(self::TRACKING_DAYS),
            // TikTok's grant: one query per 12 hours. The ownership check above was one.
            'last_checked_at' => $now,
            'declared_at' => $now,
        ]);
        $clip->save();

        foreach ($this->reviewReasons($clipper, $clip, $found) as $reason) {
            ClipReviewQueue::open($clip, $reason);
        }

        return $clip;
    }

    /** @return list<ClipReviewReason> decision 30 (a) first clips, else (d) the sample; Y7: and a paid promotion box that is off */
    private function reviewReasons(Clipper $clipper, Clip $clip, PlatformVideo $found): array
    {
        $settings = PlatformSettings::current();
        $earlier = Clip::query()->where('clipper_id', $clipper->id)->where('id', '<', $clip->id)->count();

        $percent = $settings->clip_review_sample_percent;
        $routine = match (true) {
            $earlier < $settings->clip_review_first_n => ClipReviewReason::FirstClips,
            $percent > 0 && Lottery::odds($percent, 100)->choose() => ClipReviewReason::Sample,
            default => null,
        };

        return array_values(array_filter([$routine, $found->paidPromotion === false ? ClipReviewReason::Disclosure : null]));
    }

    private static function alreadySubmitted(): ClipRefused
    {
        return new ClipRefused('already_submitted', 'This video has already been submitted.');
    }
}
