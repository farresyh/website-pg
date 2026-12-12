<?php

namespace App\Jobs;

use App\Models\Clipper;
use App\Services\Mail\MailSendException;
use App\Services\Mail\TransactionalMailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * ADR-148 decision 42: one PekanClip notice (bank details changed, payout ticket opened, payout
 * sent). The copy is built in the clipper's language when the event commits (ClipperMailCopy),
 * so the job only sends it. Best-effort like SendClipReviewEmailJob: logged, never retried.
 */
final class SendClipperEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** @param  array{subject: string, greeting: string, body: string, button: string}  $copy */
    public function __construct(public readonly int $clipperId, public readonly array $copy, public readonly string $path) {}

    public function handle(TransactionalMailer $mailer): void
    {
        $clipper = Clipper::query()->with('login')->find($this->clipperId);
        $email = $clipper?->login?->email;
        if ($email === null) {
            return;
        }

        try {
            $mailer->sendView($email, $this->copy['subject'], 'emails.clipper-notice', [
                'copy' => $this->copy,
                'name' => $clipper->display_name,
                'url' => rtrim((string) config('services.clippers.url'), '/').$this->path,
            ]);
        } catch (MailSendException $e) {
            Log::warning('Clipper email failed', ['clipper_id' => $clipper->id, 'subject' => $this->copy['subject'], 'error' => $e->getMessage()]);
        }
    }
}
