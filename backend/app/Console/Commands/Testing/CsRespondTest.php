<?php

namespace App\Console\Commands\Testing;

use App\Services\CsAssistant\CsResponder;
use App\Services\Notification\WhatsAppRecipient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Test-only helper: a separate OS process for
 * tests/Concurrency/CsRespondConcurrencyTest.php, so several workers answer
 * the same message for real.
 */
#[Signature('app:cs-test-respond {messageId}')]
#[Description('Test-only: answer one kept customer message.')]
class CsRespondTest extends Command
{
    public function handle(CsResponder $responder): int
    {
        $responder->respond((int) $this->argument('messageId'), WhatsAppRecipient::phone('60123456789'));

        return self::SUCCESS;
    }
}
