<?php

namespace App\Console\Commands\Supplier;

use App\Models\Supplier;
use App\Models\SupplierBalanceReading;
use App\Services\Supplier\SupplierBalanceReader;
use App\Services\Supplier\SupplierConfigSchema;
use App\Services\Supplier\SupplierNotConfiguredException;
use App\Services\Supplier\UnsupportedSupplierException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * ADR-083 2026-12-04 addendum, decision 3: every five minutes, reads each
 * active, configured API supplier whose reading interval has passed
 * (Middleware → Suppliers, default 60 minutes). The reading itself, its
 * drift decision and the drift email are `SupplierBalanceReader`'s; each
 * new balance queues the buffer check (ADR-115 2026-11-05 addendum,
 * decision 6), which is how the daily check now runs hourly.
 *
 * One supplier failing (breaker open, unreachable) is an ordinary failed
 * reading, so the task stays green. Any other exception is a bug: that
 * supplier is skipped, the rest are still read, and the task exits FAILURE
 * so ADR-122's heartbeat turns health red.
 */
#[Signature('app:refresh-supplier-balances')]
#[Description("Read each active, configured API supplier's balance beside our ledger, when its reading interval has passed.")]
class RefreshSupplierBalancesCommand extends Command
{
    /** A run every five minutes would otherwise read a 60-minute supplier at 65. */
    private const DUE_SLACK_SECONDS = 150;

    public function handle(SupplierBalanceReader $reader): int
    {
        $this->logUnconfigured();
        $crashed = false;

        foreach (Supplier::balanceReadable() as $supplier) {
            $last = SupplierBalanceReading::query()->where('supplier_id', $supplier->id)->latest('id')->first(['taken_at'])?->taken_at;
            if ($last !== null && now()->diffInSeconds($last, true) < $supplier->balanceReadingMinutes() * 60 - self::DUE_SLACK_SECONDS) {
                continue;
            }

            try {
                $reading = $reader->read($supplier, SupplierBalanceReading::SOURCE_SCHEDULED);
                $this->info("'{$supplier->slug}' {$reading->outcome}: {$reading->reported_balance} against ledger {$reading->ledger_balance} {$supplier->currency}");
            } catch (UnsupportedSupplierException|SupplierNotConfiguredException $e) {
                $this->warn("Skipping '{$supplier->slug}': {$e->getMessage()}");
            } catch (Throwable $e) {
                $crashed = true;
                report($e);
                $supplier->update(['last_tested_at' => now(), 'last_test_result' => 'failed: [ERROR] '.Str::limit($e->getMessage(), 200)]);
                $this->error("'{$supplier->slug}' balance reading crashed: {$e->getMessage()}");
            }
        }

        return $crashed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * ADR-069 stress-test Q5: an active API supplier left partly configured
     * must not drop out of the readings silently. Logged once an hour, not
     * on every five-minute run.
     */
    private function logUnconfigured(): void
    {
        if (! Cache::add('supplier-balance-reading:unconfigured-logged', true, 3600)) {
            return;
        }

        Supplier::query()->where('is_active', true)->apiBacked()->get()->each(function (Supplier $s) {
            $missing = SupplierConfigSchema::missingKeys($s->driver, $s->api_config ?? []);
            if ($missing !== []) {
                Log::info('refresh-supplier-balances: skipping supplier — not fully configured', ['supplier' => $s->slug, 'missing' => $missing]);
            }
        });
    }
}
