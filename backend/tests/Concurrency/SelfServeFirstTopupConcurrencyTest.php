<?php

namespace Tests\Concurrency;

use App\Models\PartnerApplication;
use App\Models\Reseller;
use App\Models\ResellerTier;
use App\Models\ResellerWalletTierChange;
use App\Models\WalletTopupAttempt;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Services\PartnerApplication\PartnerApplicationStatus;
use App\Services\Reseller\ResellerTierChangeService;
use App\Services\Reseller\WalletTopupAttemptStatus;
use Illuminate\Support\Facades\Process;
use Tests\Concerns\FreshMigratedDatabase;
use Tests\TestCase;

/**
 * ADR-133 2026-12-23 addendum, decisions 7–8: two first top-ups of one self-serve account (an S
 * checkout left open, then SS) paid at the same moment. Both credit; exactly one opens the account,
 * and the tier is the one that payment bought, with one initial history row.
 *
 * Requires: docker compose up -d (backend/docker-compose.yml)
 * Run with: php artisan test -c phpunit.concurrency.xml
 */
class SelfServeFirstTopupConcurrencyTest extends TestCase
{
    use FreshMigratedDatabase;

    public function test_two_first_payments_racing_open_the_account_once_on_the_tier_that_won(): void
    {
        $tierS = ResellerTier::query()->create(['name' => 'Tier S', 'markup_percent' => 8, 'is_active' => true, 'sort_order' => 3, 'self_serve_first_topup_sen' => 100_00]);
        $tierSS = ResellerTier::query()->create(['name' => 'Tier SS', 'markup_percent' => 6, 'is_active' => true, 'sort_order' => 2, 'self_serve_first_topup_sen' => 300_00]);
        $reseller = Reseller::query()->create(['business_name' => 'Race Self-Serve', 'is_active' => true, 'reseller_tier_id' => $tierSS->id]);
        app(LedgerService::class)->openAccount(LedgerOwnerType::ResellerWallet, $reseller->id);
        app(ResellerTierChangeService::class)->recordInitial($reseller);
        $application = PartnerApplication::query()->create([
            'status' => PartnerApplicationStatus::AwaitingPayment, 'source' => 'public', 'self_serve' => true,
            'applicant_type' => PartnerApplication::TYPE_INDIVIDUAL, 'owner_name' => 'Race', 'email' => 'race@example.test',
            'active_email' => 'race@example.test', 'phone' => '0123456789', 'reseller_id' => $reseller->id,
        ]);

        $attempt = fn (ResellerTier $tier, string $ref) => WalletTopupAttempt::query()->create([
            'reseller_id' => $reseller->id, 'first_tier_id' => $tier->id, 'reference' => $ref,
            'amount_sen' => $tier->self_serve_first_topup_sen, 'total_charged_sen' => $tier->self_serve_first_topup_sen + 100,
            'channel_code' => 'fpx', 'gateway' => 'chip', 'status' => WalletTopupAttemptStatus::Pending->value,
            'expires_at' => now()->addMinutes(30),
        ]);
        $attempt($tierS, 'WTT-SELF-RACE-S');
        $attempt($tierSS, 'WTT-SELF-RACE-SS');

        $env = [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306',
            'DB_DATABASE' => 'kerox', 'DB_USERNAME' => 'kerox', 'DB_PASSWORD' => 'kerox', 'QUEUE_CONNECTION' => 'sync',
        ];
        $files = ['WTT-SELF-RACE-S' => tempnam(sys_get_temp_dir(), 'self_serve_race_'), 'WTT-SELF-RACE-SS' => tempnam(sys_get_temp_dir(), 'self_serve_race_')];
        $processes = collect($files)->map(fn (string $file, string $ref) => Process::path(base_path())->env($env)
            ->start([PHP_BINARY, 'artisan', 'app:reseller-wallet-topup-test-complete', $ref, $file]));
        $processes->each->wait();

        foreach ($files as $file) {
            $result = (string) file_get_contents($file);
            unlink($file);
            $this->assertStringNotContainsString('error:', $result, $result);
        }

        $this->assertSame(400_00, app(LedgerService::class)->balance(LedgerOwnerType::ResellerWallet, $reseller->id), 'both payments credit');
        $this->assertSame(PartnerApplicationStatus::Approved, $application->fresh()->status);
        $history = ResellerWalletTierChange::query()->where('reseller_id', $reseller->id)->get();
        $this->assertCount(1, $history);
        $this->assertSame($reseller->fresh()->reseller_tier_id, $history->first()->to_tier_id);
        $this->assertContains($reseller->fresh()->reseller_tier_id, [$tierS->id, $tierSS->id]);
    }
}
