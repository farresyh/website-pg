<?php

namespace App\Console\Commands\Voucher;

use App\Services\Voucher\MarketingVoucherCost;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** ADR-153 decision 6: see MarketingVoucherCost::sweepExpired(). Daily, so a missed run catches up; the month close runs it too. */
#[Signature('app:return-expired-marketing-vouchers')]
#[Description('Return the unspent part of every expired marketing voucher to the envelope it was charged to.')]
class ReturnExpiredMarketingVouchersCommand extends Command
{
    public function handle(MarketingVoucherCost $cost): int
    {
        $this->info($cost->sweepExpired().' marketing voucher(s) returned their unspent part.');

        return self::SUCCESS;
    }
}
