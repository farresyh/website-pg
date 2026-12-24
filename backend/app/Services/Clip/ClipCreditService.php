<?php

namespace App\Services\Clip;

use App\Models\AdminUser;
use App\Models\CampaignClipTerms;
use App\Models\Clip;
use App\Models\ClipSnapshot;
use App\Models\LedgerEntry;
use App\Models\PlatformSettings;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use Illuminate\Support\Facades\DB;

/**
 * ADR-148 PR 5: the one writer of clip money: credits (S9), reversals (decisions 34, 37, T1)
 * and the catch-up on restore or on clearing a hold (S12, C5).
 *
 * A credit is a target, never an increment: `worthSen(clip, counted views) − net credited`,
 * capped by the campaign's budget left. Every path takes the same lock order, the campaign's
 * clip-terms row, then the clip, then (for a reversal) the clipper's ledger account (T2, S10),
 * and reads "budget used" only after the terms lock (the REPEATABLE READ gotcha of 2026-11-16).
 * Ledger rows carry `reference_type = 'clip'` (S11).
 */
final class ClipCreditService
{
    public const CREDIT = 'clip_credit';

    public const REVERSAL = 'clip_reversal';

    public function __construct(
        private readonly LedgerService $ledger,
        private readonly ClipTermsService $terms,
    ) {}

    /** Net sen credited to this clip (credits minus reversals). */
    public function netCreditedSen(int $clipId): int
    {
        return (int) LedgerEntry::query()
            ->where('owner_type', LedgerOwnerType::Clipper->value)
            ->where('reference_type', 'clip')->where('reference_id', $clipId)
            ->sum('amount');
    }

    /**
     * Net sen credited per clip, for a page of clips.
     *
     * @param  list<int>  $clipIds
     * @return array<int, int>
     */
    public function netCreditedByClip(array $clipIds): array
    {
        if ($clipIds === []) {
            return [];
        }

        return LedgerEntry::query()
            ->where('owner_type', LedgerOwnerType::Clipper->value)
            ->where('reference_type', 'clip')->whereIn('reference_id', $clipIds)
            ->groupBy('reference_id')->selectRaw('reference_id, SUM(amount) as net')
            ->pluck('net', 'reference_id')->map(fn ($v) => (int) $v)->all();
    }

    /**
     * One 12-hour check of a tracking clip (decisions 32–34, C5, C6). `$views` is null when the
     * platform did not return the clip; `$hashtagPresent` is null then too. `$likes` and
     * `$comments` are risk signals only (TikTok's 2026-12-06 grant): kept on the snapshot for
     * the reviewer, never part of what is owed.
     */
    public function applyCheck(int $clipId, ?int $views, ?bool $hashtagPresent, ?int $likes = null, ?int $comments = null, ?bool $paidPromotion = null): void
    {
        $campaignId = self::campaignIdOf($clipId);
        DB::transaction(function () use ($campaignId, $clipId, $views, $hashtagPresent, $likes, $comments, $paidPromotion) {
            [$terms, $clip] = $this->lock($campaignId, $clipId);
            if ($clip->status !== ClipStatus::Tracking || now()->gte($clip->tracking_ends_at)) {
                return;
            }

            $snapshot = (new ClipSnapshot)->forceFill(['clip_id' => $clip->id, 'checked_at' => now(), 'views' => $views, 'likes' => $likes, 'comments' => $comments, 'hashtag_present' => $hashtagPresent]);
            $snapshot->save();
            $clip->forceFill(['last_checked_at' => now()]);

            if ($views === null || $hashtagPresent !== true) {
                $this->missed($clip);
                $clip->save();

                return;
            }

            // Y7: a flag for a person, not a refusal; asked once, so an approved clip is not asked again.
            if ($paidPromotion === false && ! ClipReviewQueue::everOpened($clip, ClipReviewReason::Disclosure)) {
                ClipReviewQueue::open($clip, ClipReviewReason::Disclosure);
            }
            if ($clip->counted_views > 0 && $views * 10 < $clip->counted_views * 9) {
                ClipReviewQueue::open($clip, ClipReviewReason::Drop);
            }
            $before = $clip->counted_views;
            $clip->forceFill(['missing_checks' => 0, 'counted_views' => max($before, $views)])->save();

            // C5: a spike is what THIS check's new views are worth, not what is owed: a clip
            // capped by a full budget keeps an owed amount that grows without any spike. By
            // worthSen(), so reaching a high minimum counts in full and views past the cap do not (M3).
            $growthSen = self::worthSen($clip, $clip->counted_views) - self::worthSen($clip, $before);
            $owed = $this->owedSen($clip);
            if ($owed > 0 && $clip->held_at === null) {
                if ($growthSen > PlatformSettings::current()->clip_spike_hold_sen && ! self::likeRatePasses($views, $likes)) {
                    $clip->forceFill(['held_at' => now()])->save();
                    ClipReviewQueue::open($clip, ClipReviewReason::Spike);
                } else {
                    $this->credit($terms, $clip, $owed, "clip:{$clip->id}:snap:{$snapshot->id}");
                }
            }

            if ($this->netCreditedSen($clip->id) > PlatformSettings::current()->clip_review_earnings_sen
                && ! ClipReviewQueue::everOpened($clip, ClipReviewReason::Earnings)) {
                ClipReviewQueue::open($clip, ClipReviewReason::Earnings);
            }
        });
    }

    /**
     * Decision 34, S12: an admin puts an unavailable clip back. Its earnings are credited again
     * at once, and the restore is refused when the budget left cannot cover them.
     */
    public function restore(int $clipId, AdminUser $by): void
    {
        $campaignId = self::campaignIdOf($clipId);
        DB::transaction(function () use ($campaignId, $clipId, $by) {
            [$terms, $clip] = $this->lock($campaignId, $clipId);
            if ($clip->status !== ClipStatus::Unavailable) {
                throw new ClipRefused('not_unavailable', 'Only an unavailable clip can be restored.');
            }

            $owed = $this->owedSen($clip);
            $key = "clip:{$clip->id}:restore:".$clip->unavailable_at->getTimestamp();
            $left = $terms->budget_sen - $this->terms->usedSen($terms);
            if ($owed > $left) {
                throw new ClipRefused('budget_short', sprintf('Raise the campaign budget by RM%s first.', number_format(($owed - $left) / 100, 2)));
            }

            $clip->forceFill([
                'status' => now()->gte($clip->tracking_ends_at) ? ClipStatus::Final : ClipStatus::Tracking,
                'unavailable_at' => null,
                'missing_checks' => 0,
            ])->save();
            if ($owed > 0) {
                $this->credit($terms, $clip, $owed, $key, $by->id, 'Restored by an admin');
            }
        });
    }

    /** Decision 11: an admin puts any live clip in the queue (a spot check), to approve or reject it. */
    public function sendToReview(int $clipId): void
    {
        $campaignId = self::campaignIdOf($clipId);
        DB::transaction(function () use ($campaignId, $clipId) {
            [, $clip] = $this->lock($campaignId, $clipId);
            if (! in_array($clip->status, [ClipStatus::Tracking, ClipStatus::Final], true)) {
                throw new ClipRefused('not_reviewable', 'Only a counting or final clip can be sent to review.');
            }
            ClipReviewQueue::open($clip, ClipReviewReason::SpotCheck);
        });
    }

    /**
     * Consent addendum C5: approving a held clip clears the hold and credits what it earned
     * meanwhile, up to the budget left (the clip may have reached its 30 days while held).
     * Called inside ClipReviewService's transaction, with the terms and clip rows locked.
     */
    public function releaseHold(CampaignClipTerms $terms, Clip $clip, AdminUser $by, int $reviewId): void
    {
        if ($clip->held_at === null) {
            return;
        }
        $clip->forceFill(['held_at' => null])->save();

        $owed = $this->owedSen($clip);
        if ($owed > 0) {
            $this->credit($terms, $clip, $owed, "clip:{$clip->id}:release:{$reviewId}", $by->id, 'Hold cleared by an admin');
        }
    }

    /** Decisions 34, 37: everything the clip earned is reversed, dated now. */
    public function reverseAll(Clip $clip, string $reason, ?int $by = null): void
    {
        $net = $this->netCreditedSen($clip->id);
        if ($net > 0) {
            $this->ledger->clawback(LedgerOwnerType::Clipper, $clip->clipper_id, $net, self::REVERSAL, 'clip', $clip->id, $by, $reason);
        }
    }

    /**
     * A clip's campaign, read BEFORE the transaction: under REPEATABLE READ the first plain read
     * in a transaction fixes its snapshot, so a read here, ahead of the locks, would make the
     * later "budget used" and "net credited" sums miss a credit committed while this one waited
     * for the lock (the 2026-11-16 gotcha; found by ClipCreditConcurrencyTest). A clip's
     * campaign never changes, so reading it unlocked is safe.
     */
    public static function campaignIdOf(int $clipId): int
    {
        return (int) Clip::query()->whereKey($clipId)->value('campaign_id');
    }

    /**
     * The terms row, then the clip, both locked (T2). Must be the first statement of the
     * caller's transaction (see campaignIdOf()).
     *
     * @return array{0: CampaignClipTerms, 1: Clip}
     */
    public function lock(int $campaignId, int $clipId): array
    {
        $terms = CampaignClipTerms::query()->where('campaign_id', $campaignId)->lockForUpdate()->firstOrFail();
        $clip = Clip::query()->lockForUpdate()->findOrFail($clipId);

        return [$terms, $clip];
    }

    /**
     * C6: a spike whose like rate at this check reaches the panel line is organic enough to
     * credit. Below it, or with no like count, the spike is held for a person (C5): a low rate
     * is a signal for review, never a rejection on its own (TikTok's grant, condition 3).
     */
    private static function likeRatePasses(int $views, ?int $likes): bool
    {
        return $likes !== null && $views > 0
            && $likes * 10_000 >= $views * PlatformSettings::current()->clip_spike_like_pass_bp;
    }

    /**
     * What a clip is worth at a view count, on the terms frozen on it at submit (M1, M2): nothing
     * below its minimum views, then `floor(views × rate ÷ 1000)` from the first view, up to its
     * cap. The one place a clip's price is computed; 0 means no limit.
     */
    public static function worthSen(Clip $clip, ?int $views): int
    {
        if ($views === null || $views < $clip->min_views) {
            return 0;
        }
        $sen = intdiv($views * $clip->rate_per_1k_sen, 1000);

        return $clip->max_per_clip_sen > 0 ? min($sen, $clip->max_per_clip_sen) : $sen;
    }

    /** S9: what the clip is owed now, before the budget cap. */
    private function owedSen(Clip $clip): int
    {
        return self::worthSen($clip, $clip->counted_views) - $this->netCreditedSen($clip->id);
    }

    private function credit(CampaignClipTerms $terms, Clip $clip, int $owed, string $key, ?int $by = null, ?string $reason = null): void
    {
        $amount = min($owed, max(0, $terms->budget_sen - $this->terms->usedSen($terms)));
        if ($amount > 0) {
            $this->ledger->credit(LedgerOwnerType::Clipper, $clip->clipper_id, $amount, self::CREDIT, 'clip', $clip->id, $by, $reason, $key);
        }
    }

    private function missed(Clip $clip): void
    {
        $clip->forceFill(['missing_checks' => $clip->missing_checks + 1]);
        if ($clip->missing_checks < 2) {
            ClipReviewQueue::open($clip, ClipReviewReason::Missing);

            return;
        }

        $clip->forceFill(['status' => ClipStatus::Unavailable, 'unavailable_at' => now()]);
        $this->reverseAll($clip, 'Clip deleted, made private or without its hashtag at two checks in a row');
    }
}
