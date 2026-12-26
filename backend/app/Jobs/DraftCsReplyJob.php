<?php

namespace App\Jobs;

use App\Services\CsAssistant\CsResponder;
use App\Services\Notification\WhatsAppRecipient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * ADR-136 decision 22: answers a customer burst once the customer has been
 * quiet for the panel's wait, on the `cs-assistant` lane. The address and name
 * travel here, encrypted, because `cs_messages` keeps neither (2026-12-26
 * addendum, decision 5).
 */
class DraftCsReplyJob implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Once: a second try could answer twice. A death ends in a handover instead (failed()). */
    public int $tries = 1;

    public int $timeout = 150;

    public function __construct(
        public readonly int $messageId,
        public readonly WhatsAppRecipient $customer,
        public readonly ?string $name = null,
        public readonly bool $answered = false,
    ) {
        $this->onQueue('cs-assistant');
    }

    public function handle(CsResponder $responder): void
    {
        $responder->respond($this->messageId, $this->customer, $this->name, $this->answered);
    }

    public function failed(?Throwable $e): void
    {
        if (! $this->answered) {
            app(CsResponder::class)->handOverUnanswered($this->messageId, $this->customer, $this->name);
        }
    }
}
