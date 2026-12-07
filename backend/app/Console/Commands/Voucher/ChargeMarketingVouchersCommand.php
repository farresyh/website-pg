<?php

namespace App\Console\Commands\Voucher;

use App\Models\Voucher;
use App\Services\Voucher\MarketingVoucherCost;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * ADR-153 decision 13: charges every marketing voucher issued before
 * ADR-153 to the envelope the settings name, dated its own issue day. Its
 * `voucher_issued` ledger debit already exists and is not touched. A
 * second run changes nothing (each charge has its idempotency key). A merge
 * target is never charged: its sources were.
 */
#[Signature('app:charge-marketing-vouchers {--dry-run : List what would be charged, write nothing}')]
#[Description('Charge marketing vouchers issued before ADR-153 to the marketing voucher envelope.')]
class ChargeMarketingVouchersCommand extends Command
{
    public function handle(MarketingVoucherCost $cost): int
    {
        $vouchers = Voucher::query()->marketing()
            ->whereDoesntHave('mergesAsTarget')
            ->whereDoesntHave('envelopePostings')
            ->orderBy('id')
            ->get();

        foreach ($vouchers as $voucher) {
            $this->line(sprintf('%s  RM%s  issued %s  %s', $voucher->code, number_format($voucher->amount / 100, 2), $voucher->created_at->toDateTimeString(), $voucher->reason));
        }

        if (! $this->option('dry-run')) {
            $vouchers->each(fn (Voucher $voucher) => DB::transaction(fn () => $cost->charge(Voucher::query()->lockForUpdate()->findOrFail($voucher->id), null)));
        }

        $this->info(sprintf('%d marketing voucher(s) %s.', $vouchers->count(), $this->option('dry-run') ? 'would be charged' : 'charged'));

        return self::SUCCESS;
    }
}
