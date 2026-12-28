<?php

namespace App\Console\Commands\Sandbox;

use App\Models\Order;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * ADR-160 decision 7: test orders are deleted after 30 days, their legs,
 * attempts and scenario with them (foreign keys). Test balance entries stay:
 * a balance is the sum of its entries.
 */
#[Signature('app:prune-sandbox-orders')]
#[Description('Delete test orders older than 30 days.')]
class PruneSandboxOrdersCommand extends Command
{
    private const RETENTION_DAYS = 30;

    public function handle(): int
    {
        $deleted = Order::query()
            ->where('is_test', true)
            ->where('created_at', '<=', now()->subDays(self::RETENTION_DAYS))
            ->delete();

        $this->info("Deleted {$deleted} test order(s).");
        Log::info('Pruned test orders', ['deleted' => $deleted]);

        return self::SUCCESS;
    }
}
