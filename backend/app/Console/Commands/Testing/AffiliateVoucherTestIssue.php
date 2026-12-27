<?php

namespace App\Console\Commands\Testing;

use App\Services\Voucher\VoucherService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * Test-only helper: a genuinely separate OS process for
 * tests/Concurrency/EventPromoConcurrencyTest.php, so two vouchers race for
 * the same affiliate's balance.
 */
#[Signature('app:affiliate-voucher-test-issue {affiliateId} {adminId} {amountSen} {key} {resultFile}')]
#[Description('Test-only: issue one voucher an affiliate pays for and write the outcome to a result file.')]
class AffiliateVoucherTestIssue extends Command
{
    public function handle(VoucherService $vouchers): int
    {
        try {
            $vouchers->issue('race@example.com', (int) $this->argument('amountSen'), 'Race', now()->addDays(5)->toDateString(), (int) $this->argument('adminId'), null,
                (int) $this->argument('affiliateId'), idempotencyKey: $this->argument('key'), agreementNote: 'test');
            $outcome = 'created';
        } catch (ValidationException) {
            $outcome = 'refused';
        } catch (\Throwable $e) {
            $outcome = 'error: '.$e->getMessage();
        }

        file_put_contents($this->argument('resultFile'), $outcome);

        return self::SUCCESS;
    }
}
