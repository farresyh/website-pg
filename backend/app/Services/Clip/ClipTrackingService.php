<?php

namespace App\Services\Clip;

use App\Models\Clip;
use App\Models\ClipperPlatformAccount;
use App\Models\ClipSnapshot;
use App\Services\Clip\Platform\ClipPlatformRegistry;
use App\Services\Clip\Platform\ClipPlatformUnavailable;
use App\Services\Clipper\ClipperStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * ADR-148 decision 32, consent addendum C3/C4: the 12-hour check. Runs hourly and checks each
 * tracking clip once its last check is 12 hours old, plus once in its final hour, grouped by
 * connected account (the
 * provider batches 20 IDs per TikTok call). Never checks a clip after its 30 days: those
 * become final. Each clip's result is applied in its own transaction (ClipCreditService), so
 * one failure never undoes another clip's credit.
 */
final class ClipTrackingService
{
    public const CHECK_EVERY_HOURS = 12;

    /** An hourly run picks a clip a little early rather than an hour late. */
    private const SLACK_MINUTES = 15;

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
            ->where(fn ($q) => $q->whereNull('last_checked_at')
                ->orWhere('last_checked_at', '<=', now()->subHours(self::CHECK_EVERY_HOURS)->addMinutes(self::SLACK_MINUTES))
                // The last check falls in the final hour, so views up to day 30 count.
                ->orWhere(fn ($q) => $q->where('tracking_ends_at', '<=', now()->addHour())
                    ->whereRaw('last_checked_at < '.$this->hoursBefore('tracking_ends_at', 2))))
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
                );
                $checked++;
            }
        }

        return ['checked' => $checked, 'finalised' => $finalised, 'skipped_accounts' => $skipped];
    }

    /** `$column` minus `$hours`, in the connection's SQL (the test suite runs sqlite). */
    private function hoursBefore(string $column, int $hours): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "datetime({$column}, '-{$hours} hours')"
            : "DATE_SUB({$column}, INTERVAL {$hours} HOUR)";
    }

    /** Decision 43: raw platform statistics are kept 30 days. */
    public function pruneSnapshots(): int
    {
        return ClipSnapshot::query()->where('checked_at', '<', now()->subDays(self::SNAPSHOT_RETENTION_DAYS))->delete();
    }
}
