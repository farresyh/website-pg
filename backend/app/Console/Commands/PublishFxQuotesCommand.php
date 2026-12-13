<?php

namespace App\Console\Commands;

use App\Services\Currency\FxQuotePublisher;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * ADR-154 2026-12-13 quote addendum, decision 5: publishes the foreign
 * currencies' daily selling quote. Every 15 minutes and idempotent; exits
 * non-zero when a currency could not be published, so the heartbeat shows it.
 */
#[Signature('app:publish-fx-quotes')]
#[Description('Publish the daily SGD/PHP selling quote from HitPay\'s rate (ADR-154).')]
class PublishFxQuotesCommand extends Command
{
    public function handle(FxQuotePublisher $publisher): int
    {
        return $publisher->run(CarbonImmutable::now()) ? self::SUCCESS : self::FAILURE;
    }
}
