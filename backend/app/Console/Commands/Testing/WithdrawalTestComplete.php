<?php

namespace App\Console\Commands\Testing;

use App\Models\AdminUser;
use App\Models\Withdrawal;
use App\Services\Withdrawal\WithdrawalPayoutService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Test-only helper, same pattern as WithdrawalTestApprove: invoked as a
 * genuinely separate OS process so two complete() calls for the same
 * Withdrawal race for real, proving the row lock in
 * AffiliateWithdrawalService::recordPayout() actually serializes them.
 * The accounting disk is faked so a test run never writes a real file.
 */
#[Signature('app:withdrawal-test-complete {withdrawalId} {resultFile}')]
#[Description('Test-only: attempt to mark a single withdrawal completed and write the outcome to a result file.')]
class WithdrawalTestComplete extends Command
{
    public function handle(): int
    {
        $withdrawal = Withdrawal::query()->findOrFail((int) $this->argument('withdrawalId'));
        $resultFile = $this->argument('resultFile');

        Storage::fake(config('filesystems.accounting_disk'));

        try {
            app(WithdrawalPayoutService::class)->recordPayout($withdrawal, AdminUser::query()->firstOrFail(), now('Asia/Kuala_Lumpur')->toDateString(), 'CONCURRENCY-TEST', UploadedFile::fake()->create('payout.pdf', 10, 'application/pdf'));
            file_put_contents($resultFile, 'success');
        } catch (ValidationException $e) {
            file_put_contents($resultFile, 'failed:'.$e->getMessage());
        }

        return self::SUCCESS;
    }
}
