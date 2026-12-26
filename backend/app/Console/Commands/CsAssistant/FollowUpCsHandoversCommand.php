<?php

namespace App\Console\Commands\CsAssistant;

use App\Services\CsAssistant\Handover\CsHandovers;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** ADR-136 2026-12-26 addendum, decision 8: remind staff once, and give an unanswered chat back to the assistant. */
#[Signature('cs:follow-up-handovers')]
#[Description('Remind the CS Staff group about unanswered handovers and close the ones nobody attended.')]
class FollowUpCsHandoversCommand extends Command
{
    public function handle(CsHandovers $handovers): int
    {
        // Give up first: a chat too old to wait for is not worth a reminder.
        $closed = $handovers->giveUp();
        $reminded = $handovers->remind();

        $this->info("Reminded about {$reminded} handover(s), closed {$closed} not attended.");

        return self::SUCCESS;
    }
}
