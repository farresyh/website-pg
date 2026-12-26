<?php

namespace App\Console\Commands\Testing;

use App\Services\CsAssistant\Handover\CsHandovers;
use App\Services\Notification\WhatsAppRecipient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Test-only helper: a separate OS process for
 * tests/Concurrency/CsHandoverConcurrencyTest.php, so two workers hand the
 * same chat over for real.
 */
#[Signature('app:cs-test-open-handover {chatHash} {resultFile}')]
#[Description('Test-only: open one CS handover and write opened or already_open to a file.')]
class CsHandoverTestOpen extends Command
{
    public function handle(CsHandovers $handovers): int
    {
        $opened = $handovers->open($this->argument('chatHash'), WhatsAppRecipient::phone('60123456789'), 'late', ['lama nya']);

        file_put_contents($this->argument('resultFile'), $opened === null ? 'already_open' : 'opened');

        return self::SUCCESS;
    }
}
