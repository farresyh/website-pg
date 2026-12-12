<?php

namespace App\Jobs;

use App\Models\ClipReview;
use App\Services\Clipper\ClipperMailCopy;
use App\Services\Mail\MailSendException;
use App\Services\Mail\TransactionalMailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * ADR-148 decision 42: tells the clipper a reviewed clip was approved or rejected (with the
 * reason), in their language. Best-effort (a partner email, not a customer one): the decision is
 * already committed, so an email failure is logged, never retried into a storm.
 */
final class SendClipReviewEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public readonly int $reviewId) {}

    public function handle(TransactionalMailer $mailer): void
    {
        $review = ClipReview::query()->with(['clip.clipper.login', 'clip.campaign.clipTerms'])->find($this->reviewId);
        $clipper = $review?->clip?->clipper;
        $email = $clipper?->login?->email;
        if ($review === null || $review->decision === null || $email === null) {
            return;
        }

        $copy = ClipperMailCopy::review(
            $clipper->language,
            $review->decision === ClipReview::APPROVED,
            $review->clip->campaign->clipTerms?->title ?? $review->clip->campaign->name,
            $review->reject_reason,
        );

        try {
            $mailer->sendView($email, $copy['subject'], 'emails.clipper-notice', [
                'copy' => $copy,
                'name' => $clipper->display_name,
                'url' => rtrim((string) config('services.clippers.url'), '/').'/clips',
            ]);
        } catch (MailSendException $e) {
            Log::warning('Clip review email failed', ['clip_review_id' => $review->id, 'error' => $e->getMessage()]);
        }
    }
}
