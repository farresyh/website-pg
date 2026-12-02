<?php

namespace App\Services\Clip;

use App\Jobs\SendClipReviewEmailJob;
use App\Models\AdminUser;
use App\Models\Clip;
use App\Models\ClipReview;
use App\Services\Accounting\AccountingFileStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * ADR-148 decisions 11, 12, 30: the one writer of a review decision.
 *
 * Approve needs the admin to have seen the platform's disclosure label (decision 11: reject
 * until it is on). Reject ends the clip for good. The optional screenshot is stored before the
 * row and removed if the decision fails (AccountingFileStore). The clipper is emailed after
 * commit (decision 42).
 *
 * ponytail: no money moves yet. PR 5 adds the reversal of a rejected clip's credits here,
 * inside this transaction (terms row → clipper ledger account, T2).
 */
final class ClipReviewService
{
    public function decide(Clip $clip, AdminUser $by, bool $approve, ?string $rejectReason, bool $labelSeen, ?UploadedFile $screenshot): ClipReview
    {
        if ($approve && ! $labelSeen) {
            throw new ClipRefused('label_not_seen', 'Approve only after seeing the disclosure label on the clip.');
        }
        if (! $approve && trim((string) $rejectReason) === '') {
            throw new ClipRefused('reason_required', 'Give the clipper a reason for the rejection.');
        }

        return AccountingFileStore::storeThen($screenshot, config('filesystems.accounting_disk'), 'clips/review', now(),
            fn (?string $path) => DB::transaction(function () use ($clip, $by, $approve, $rejectReason, $labelSeen, $path) {
                $clip = Clip::query()->lockForUpdate()->findOrFail($clip->id);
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

                $clip->forceFill(['open_review_id' => null]);
                if (! $approve) {
                    $clip->forceFill(['status' => ClipStatus::Rejected, 'rejected_at' => now()]);
                }
                $clip->save();

                SendClipReviewEmailJob::dispatch($review->id)->afterCommit();

                return $review;
            }));
    }
}
