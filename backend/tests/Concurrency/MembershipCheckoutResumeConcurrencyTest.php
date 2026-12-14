<?php

namespace Tests\Concurrency;

use App\Models\MembershipCheckoutAttempt;
use App\Models\MembershipPlan;
use App\Models\PaymentMethod;
use App\Services\Membership\MembershipCheckoutAttemptStatus;
use Illuminate\Support\Facades\Process;
use Tests\Concerns\FreshMigratedDatabase;
use Tests\TestCase;

/**
 * ADR-022 2026-12-04 addendum, decision 16: two replays of one membership
 * attempt whose link was never recorded (S9) both used to ask the gateway
 * for a purchase. HitPay does not dedupe `reference_number`, so that would
 * mint two payable links for one subscription. Proves two separate
 * processes call the gateway exactly once.
 *
 * Requires: docker compose up -d (backend/docker-compose.yml)
 * Run with: php artisan test -c phpunit.concurrency.xml
 */
class MembershipCheckoutResumeConcurrencyTest extends TestCase
{
    use FreshMigratedDatabase;

    public function test_two_simultaneous_replays_call_the_gateway_only_once(): void
    {
        PaymentMethod::query()->create([
            'channel_code' => 'fpx', 'label' => 'FPX', 'category' => 'fpx', 'gateway' => 'chip',
            'is_active' => true, 'percentage_rate' => 0.0, 'flat_fee_minor' => 100,
        ]);
        $plan = MembershipPlan::query()->where('name', 'Tier 2')->firstOrFail();
        $attempt = MembershipCheckoutAttempt::query()->create([
            'affiliate_id' => $this->primaryAffiliate()->id,
            'email' => 'race@example.com',
            'membership_plan_id' => $plan->id,
            'fee_sen' => $plan->fee_sen,
            'total_charged_sen' => $plan->fee_sen + 100,
            'channel_code' => 'fpx',
            'gateway' => 'chip',
            'subscription_number' => 'MS-RACE-1',
            'idempotency_key' => 'idem-ms-race-1',
            'status' => MembershipCheckoutAttemptStatus::Pending->value,
        ]);

        $callsFile = tempnam(sys_get_temp_dir(), 'ms_race_calls_');
        $resultFileA = tempnam(sys_get_temp_dir(), 'ms_race_result_');
        $resultFileB = tempnam(sys_get_temp_dir(), 'ms_race_result_');
        file_put_contents($callsFile, '');

        $env = [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '3306',
            'DB_DATABASE' => 'kerox',
            'DB_USERNAME' => 'kerox',
            'DB_PASSWORD' => 'kerox',
        ];
        $command = fn (string $resultFile) => [PHP_BINARY, 'artisan', 'app:membership-test-initiate', (string) $attempt->id, $callsFile, $resultFile];

        $processA = Process::path(base_path())->env($env)->start($command($resultFileA));
        $processB = Process::path(base_path())->env($env)->start($command($resultFileB));
        $processA->wait();
        $processB->wait();

        $resultA = file_get_contents($resultFileA);
        $resultB = file_get_contents($resultFileB);
        $calls = file($callsFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        unlink($resultFileA);
        unlink($resultFileB);
        unlink($callsFile);

        $this->assertStringNotContainsString('error:', $resultA, "Process A errored: {$resultA}");
        $this->assertStringNotContainsString('error:', $resultB, "Process B errored: {$resultB}");
        $this->assertCount(1, $calls, 'The gateway must be called exactly once across both racing replays.');
        $this->assertSame('pr-membership-race-test', $resultA);
        $this->assertSame('pr-membership-race-test', $resultB);
    }
}
