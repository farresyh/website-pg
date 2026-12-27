<?php

namespace App\Console\Commands\Testing;

use App\Models\Affiliate;
use App\Services\Campaign\EventPromoService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * Test-only helper: a genuinely separate OS process for
 * tests/Concurrency/EventPromoConcurrencyTest.php, so a new promo races
 * another promo or the monthly payout for the same affiliate's balance.
 */
#[Signature('app:event-promo-test-create {affiliateId} {code} {budgetSen} {resultFile}')]
#[Description('Test-only: make one event promo and write the outcome to a result file.')]
class EventPromoTestCreate extends Command
{
    public function handle(EventPromoService $promos): int
    {
        try {
            $promos->create(Affiliate::query()->findOrFail((int) $this->argument('affiliateId')), [
                'name' => 'Race', 'code' => $this->argument('code'), 'discount_percent' => 5, 'budget_sen' => (int) $this->argument('budgetSen'),
                'starts_at' => now()->subMinute()->toIso8601String(), 'ends_at' => now()->addDays(5)->toIso8601String(),
                'agreement_note' => 'test',
            ]);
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
