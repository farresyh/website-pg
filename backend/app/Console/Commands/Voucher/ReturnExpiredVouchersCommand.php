<?php

namespace App\Console\Commands\Voucher;

use App\Services\Voucher\VoucherCosts;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** ADR-153 decision 6, ADR-158 decision 17: see VoucherCost::sweepExpired(). Daily, so a missed run catches up; the month close runs it too. */
#[Signature('app:return-expired-vouchers')]
#[Description('Return the unspent part of every expired voucher to whoever paid for it: our envelope or the affiliate.')]
class ReturnExpiredVouchersCommand extends Command
{
    public function handle(VoucherCosts $costs): int
    {
        $this->info($costs->sweepExpired().' voucher(s) returned their unspent part.');

        return self::SUCCESS;
    }
}
