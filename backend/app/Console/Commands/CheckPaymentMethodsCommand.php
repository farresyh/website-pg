<?php

namespace App\Console\Commands;

use App\Services\Payment\PaymentMethodHealth;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * ADR-154 2026-12-27 addendum. A method that is down is an outcome, not
 * a failed run: PaymentMethodHealth alerts about it.
 */
#[Signature('app:check-payment-methods')]
#[Description('Hide a foreign payment method that cannot start a payment, and show it again once it can (ADR-154).')]
class CheckPaymentMethodsCommand extends Command
{
    public function handle(PaymentMethodHealth $health): int
    {
        $health->run(CarbonImmutable::now());

        return self::SUCCESS;
    }
}
