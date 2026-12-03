<?php

namespace App\Console\Commands\Testing;

use App\Models\AdminUser;
use App\Models\Clip;
use App\Models\Clipper;
use App\Models\Withdrawal;
use App\Services\Clip\ClipCreditService;
use App\Services\Clip\ClipRefused;
use App\Services\Clip\ClipReviewService;
use App\Services\Clipper\ClipperPayoutService;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Services\Withdrawal\WithdrawalPayoutService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Test-only helper: invoked as a genuinely separate OS process by
 * tests/Concurrency/ClipCreditConcurrencyTest.php, so a clip check and a review decision
 * race for real (ADR-148 PR 5, T2's lock order), and a reversal races the payout opener or
 * approve (PR 6, tests/Concurrency/ClipperPayoutConcurrencyTest.php).
 *
 * `clipId` is the clip (check, reject), the clipper (open, clawback: `views` sen reversed, T1's
 * locked path) or the withdrawal (approve).
 */
#[Signature('app:clip-test-act {action} {clipId} {views} {adminId} {resultFile}')]
#[Description('Test-only: one clip check, reject, payout open or payout approve, writing the outcome.')]
class ClipTestAct extends Command
{
    public function handle(ClipCreditService $credits, ClipReviewService $reviews, ClipperPayoutService $payouts, WithdrawalPayoutService $withdrawals): int
    {
        $clipId = (int) $this->argument('clipId');
        $admin = fn () => AdminUser::query()->findOrFail((int) $this->argument('adminId'));
        try {
            match ($this->argument('action')) {
                'check' => $credits->applyCheck($clipId, (int) $this->argument('views'), true),
                'reject' => $reviews->decide(Clip::query()->findOrFail($clipId), $admin(), false, 'Race test', false, null),
                'open' => $payouts->openMonthly(Clipper::query()->findOrFail($clipId)),
                'clawback' => app(LedgerService::class)->clawback(LedgerOwnerType::Clipper, $clipId, (int) $this->argument('views'), ClipCreditService::REVERSAL, 'clip', null, null, 'Race test'),
                'approve' => $withdrawals->approve(Withdrawal::query()->findOrFail($clipId), $admin()),
            };
            file_put_contents($this->argument('resultFile'), 'ok');
        } catch (ClipRefused $e) {
            file_put_contents($this->argument('resultFile'), 'refused:'.$e->reason);
        } catch (ValidationException $e) {
            file_put_contents($this->argument('resultFile'), 'invalid:'.$e->getMessage());
        } catch (Throwable $e) {
            file_put_contents($this->argument('resultFile'), 'error: '.$e->getMessage());
        }

        return self::SUCCESS;
    }
}
