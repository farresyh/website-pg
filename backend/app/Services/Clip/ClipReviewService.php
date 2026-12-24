<?php

namespace App\Services\Clip;

use App\Jobs\SendClipperEmailJob;
use App\Jobs\SendClipReviewEmailJob;
use App\Models\AdminUser;
use App\Models\Clip;
use App\Models\ClipReview;
use App\Services\Accounting\AccountingFileStore;
use App\Services\Clipper\ClipperMailCopy;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * ADR-148 decisions 11, 12, 30, 37, consent addendum C5: the one writer of a review decision.
 *
 * Approve needs the admin to have seen the platform's disclosure label (decision 11) and
 * clears a spike hold, crediting what the clip earned meanwhile. Reject ends the clip for good
 * and reverses everything it earned, dated now. Lock order as every clip money path: terms row,
 * clip, then the clipper's ledger account (T2). The optional screenshot is stored before the
 * row and removed if the decision fails; the clipper is emailed after commit (decision 42).
 */
final class ClipReviewService
{
    public function __construct(private readonly ClipCreditService $credits) {}

    public function decide(Clip $clip, AdminUser $by, bool $approve, ?string $rejectReason, bool $labelSeen, ?UploadedFile $screenshot): ClipReview
    {
        if ($approve && ! $labelSeen) {
            throw new ClipRefused('label_not_seen', 'Approve only after seeing the disclosure label on the clip.');
        }
        if (! $approve && trim((string) $rejectReason) === '') {
            throw new ClipRefused('reason_required', 'Give the clipper a reason for the rejection.');
        }

        $campaignId = ClipCreditService::campaignIdOf($clip->id);

        return AccountingFileStore::storeThen($screenshot, config('filesystems.accounting_disk'), 'clips/review', now(),
            fn (?string $path) => DB::transaction(function () use ($campaignId, $clip, $by, $approve, $rejectReason, $labelSeen, $path) {
                [$terms, $clip] = $this->credits->lock($campaignId, $clip->id);
                $review = $clip->open_review_id === null ? null : ClipReview::query()->lockForUpdate()->find($clip->open_review_id);
                if ($review === null || $review->decided_at !== null) {
                    throw new ClipRefused('no_open_review', 'This clip is not waiting for review (someone may have just decided it).');
                }

                $review->forceFill([
                    'decision' => $approve ? ClipReview::APPROVED : ClipReview::REJECTED,
                    'decided_at' => now(),
                    'decided_by' => $by->id,
                    'reject_reason' => $approve ? null : trim((string) $rejectReason),
                    'disclosure_label_seen' => $labelSeen,
                    'screenshot_path' => $path,
                ])->save();

                if ($approve && $clip->held_at !== null && $by->role !== 'super_admin') {
                    // B5 (founder, 2026-12-02): clearing a hold credits money, so only a super admin may.
                    throw new ClipRefused('super_admin_only', 'Only a super admin can approve a held clip.');
                }

                $clip->forceFill(['open_review_id' => null])->save();
                if ($approve) {
                    $this->credits->releaseHold($terms, $clip, $by, $review->id);
                } else {
                    $clip->forceFill(['status' => ClipStatus::Rejected, 'rejected_at' => now(), 'held_at' => null])->save();
                    $this->credits->reverseAll($clip, 'Rejected in review: '.trim((string) $rejectReason), $by->id);
                }

                SendClipReviewEmailJob::dispatch($review->id)->afterCommit();

                return $review;
            }));
    }

    /**
     * Y26: asks the clipper, once per review, to turn the platform's disclosure label on. A
     * rejection is final and both platforms allow the label after posting, so this comes first.
     * The review stays open: nothing is decided and no money moves.
     */
    public function askLabel(Clip $clip): void
    {
        $campaignId = ClipCreditService::campaignIdOf($clip->id);
        DB::transaction(function () use ($campaignId, $clip) {
            [$terms, $clip] = $this->credits->lock($campaignId, $clip->id);
            $review = $clip->open_review_id === null ? null : ClipReview::query()->lockForUpdate()->find($clip->open_review_id);
            if ($review === null || ! in_array($clip->status, [ClipStatus::Tracking, ClipStatus::Final], true)) {
                throw new ClipRefused('no_open_review', 'This clip is not waiting for review (someone may have just decided it).');
            }
            if ($review->label_asked_at !== null) {
                throw new ClipRefused('label_already_asked', 'The clipper was already asked to turn the label on.');
            }
            $review->forceFill(['label_asked_at' => now()])->save();

            SendClipperEmailJob::dispatch($clip->clipper_id, ClipperMailCopy::askLabel($clip->clipper->language, $clip->platform, (string) $terms->title), '/clips')->afterCommit();
        });
    }
}
