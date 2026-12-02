<?php

namespace App\Console\Commands\Testing;

use App\Models\AdminUser;
use App\Models\Clip;
use App\Services\Clip\ClipCreditService;
use App\Services\Clip\ClipRefused;
use App\Services\Clip\ClipReviewService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

/**
 * Test-only helper: invoked as a genuinely separate OS process by
 * tests/Concurrency/ClipCreditConcurrencyTest.php, so a clip check and a review decision
 * race for real (ADR-148 PR 5, T2's lock order).
 */
#[Signature('app:clip-test-act {action} {clipId} {views} {adminId} {resultFile}')]
#[Description('Test-only: run one clip check (action=check) or reject (action=reject) and write the outcome.')]
class ClipTestAct extends Command
{
    public function handle(ClipCreditService $credits, ClipReviewService $reviews): int
    {
        $clipId = (int) $this->argument('clipId');
        try {
            match ($this->argument('action')) {
                'check' => $credits->applyCheck($clipId, (int) $this->argument('views'), true),
                'reject' => $reviews->decide(Clip::query()->findOrFail($clipId), AdminUser::query()->findOrFail((int) $this->argument('adminId')), false, 'Race test', false, null),
            };
            file_put_contents($this->argument('resultFile'), 'ok');
        } catch (ClipRefused $e) {
            file_put_contents($this->argument('resultFile'), 'refused:'.$e->reason);
        } catch (Throwable $e) {
            file_put_contents($this->argument('resultFile'), 'error: '.$e->getMessage());
        }

        return self::SUCCESS;
    }
}
