<?php

namespace Tests\Concurrency;

use App\Models\AdminUser;
use App\Models\BudgetEnvelope;
use App\Models\BudgetEnvelopePosting;
use App\Models\LedgerEntry;
use App\Models\PlatformSettings;
use App\Services\Voucher\MarketingVoucherCost;
use App\Services\Voucher\VoucherService;
use Illuminate\Support\Facades\Process;
use Tests\Concerns\FreshMigratedDatabase;
use Tests\TestCase;

/**
 * ADR-153 decisions 5 and 6: two sweeps of one expired marketing voucher
 * (the daily task and a month-close preview, say) return its unspent part
 * once, to the envelope and to the platform ledger.
 *
 * Requires: docker compose up -d (backend/docker-compose.yml)
 * Run with: php artisan test -c phpunit.concurrency.xml
 */
class MarketingVoucherReturnConcurrencyTest extends TestCase
{
    // Not RefreshDatabase — see LedgerWithdrawConcurrencyTest for why.
    use FreshMigratedDatabase;

    private const ENV = [
        'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306',
        'DB_DATABASE' => 'kerox', 'DB_USERNAME' => 'kerox', 'DB_PASSWORD' => 'kerox',
    ];

    public function test_two_sweeps_return_an_expired_vouchers_balance_once(): void
    {
        $admin = AdminUser::factory()->superAdmin()->create();
        $envelope = BudgetEnvelope::query()->firstOrCreate(['name' => 'Marketing Budget']);
        PlatformSettings::current()->update(['marketing_voucher_envelope_id' => $envelope->id]);
        $voucher = app(VoucherService::class)->issue('race@example.com', 4300, 'Room UC', now()->addDay()->toDateString(), $admin->id, null, $this->primaryAffiliate()->id);
        $voucher->forceFill(['expires_at' => now()->subMinute()])->save();

        $runs = array_map(fn () => Process::path(base_path())->env(self::ENV)->start([PHP_BINARY, 'artisan', 'app:return-expired-marketing-vouchers']), [1, 2]);
        foreach ($runs as $run) {
            $this->assertSame(0, $run->wait()->exitCode(), $run->errorOutput());
        }

        $this->assertSame(1, BudgetEnvelopePosting::query()->where('voucher_id', $voucher->id)->where('amount_sen', '>', 0)->count());
        $this->assertSame(1, LedgerEntry::query()->where('type', MarketingVoucherCost::LEDGER_RETURN)->where('reference_id', $voucher->id)->count());
        $this->assertSame(0, $envelope->balanceSen());
    }
}
