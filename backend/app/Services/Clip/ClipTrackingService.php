<?php

namespace App\Services\Clip;

use App\Models\Clip;
use App\Models\ClipperPlatformAccount;
use App\Models\ClipSnapshot;
use App\Services\Clip\Platform\ClipPlatformRegistry;
use App\Services\Clip\Platform\ClipPlatformUnavailable;
use App\Services\Clipper\ClipperStatus;
use Illuminate\Support\Facades\Log;

/**
 * ADR-148 decision 32, consent addendum C3/C4: the 12-hour check. Runs hourly and checks each
 * tracking clip whose last query is at least 12 hours old, grouped by connected account (the
 * provider batches 20 IDs per TikTok call). TikTok's grant says "no more frequently than once
 * every 12 hours", so the submit's own ownership query counts as the first (it sets
 * `last_checked_at`), there is no slack and no extra final-hour check. The cost: views gained
 * after a clip's last check before day 30 are not counted. Never checks a clip after its 30
 * days: those become final. Each clip's result is applied in its own transaction
 * (ClipCreditService), so one failure never undoes another clip's credit.
 */
final class ClipTrackingService
{
    public const CHECK_EVERY_HOURS = 12;

    public const SNAPSHOT_RETENTION_DAYS = 30;

    public function __construct(
        private readonly ClipPlatformRegistry $platforms,
        private readonly ClipCreditService $credits,
    ) {}

    /** @return array{checked: int, finalised: int, skipped_accounts: int} */
    public function run(): array
    {
        $finalised = Clip::query()->where('status', ClipStatus::Tracking->value)->where('tracking_ends_at', '<=', now())
            ->update(['status' => ClipStatus::Final->value]);

        $due = Clip::query()
            ->where('status', ClipStatus::Tracking->value)
            ->where('tracking_ends_at', '>', now())
            // ponytail: an hourly run means a 12–13 hour cadence (about 55 checks in 30 days, not 60).
            ->where('last_checked_at', '<=', now()->subHours(self::CHECK_EVERY_HOURS))
            // An account waiting for a reconnect pauses its clips, like a suspended clipper (PR 7, M3).
            ->whereHas('platformAccount', fn ($q) => $q->usable())
            // A suspended clipper's clips pause (S5); they resume if the clipper is reactivated.
            ->whereHas('clipper', fn ($q) => $q->where('status', ClipperStatus::Active->value))
            ->with('campaign.clipTerms:id,campaign_id,hashtags')
            ->get(['id', 'campaign_id', 'clipper_platform_account_id', 'platform', 'video_id'])
            ->groupBy('clipper_platform_account_id');

        $checked = 0;
        $skipped = 0;
        foreach ($due as $accountId => $clips) {
            $account = ClipperPlatformAccount::query()->find($accountId);
            $provider = $this->platforms->for($account->platform);
            if ($provider === null) {
                $skipped++;

                continue;
            }

            try {
                $stats = $provider->readVideos($account, $clips->pluck('video_id')->filter()->values()->all());
            } catch (ClipPlatformUnavailable $e) {
                Log::warning('Clip check skipped: platform unavailable', ['account_id' => $accountId, 'error' => $e->getMessage()]);
                $skipped++;

                continue;
            }

            foreach ($clips as $clip) {
                $video = $stats[$clip->video_id] ?? null;
                $this->credits->applyCheck(
                    $clip->id,
                    $video?->views,
                    $video === null ? null : ClipHashtag::allPresent($video->caption, $clip->campaign->clipTerms?->hashtags ?? []),
                    $video?->likes,
                    $video?->comments,
                    $video?->paidPromotion,
                );
                $checked++;
            }
        }

        return ['checked' => $checked, 'finalised' => $finalised, 'skipped_accounts' => $skipped];
    }

    /** Decision 43, TikTok's grant: raw platform statistics are kept no more than 30 days (run hourly). */
    public function pruneSnapshots(): int
    {
        return ClipSnapshot::query()->where('checked_at', '<', now()->subDays(self::SNAPSHOT_RETENTION_DAYS))->delete();
    }
}
