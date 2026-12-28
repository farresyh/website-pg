<?php

namespace App\Console\Commands\Sandbox;

use App\Models\Order;
use App\Services\Order\DeliveryStatus;
use App\Services\Sandbox\SandboxOrderService;
use App\Services\Sandbox\SandboxScenario;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * ADR-160 decision 4: what the supplier's webhook, the reconcile poll and
 * the refund sweep do for a real order, for test orders only. Those three
 * leave test orders alone, so this one can stop without touching a sale.
 */
#[Signature('app:advance-sandbox-orders')]
#[Description('Play the next step of every waiting test order.')]
class AdvanceSandboxOrdersCommand extends Command
{
    /** Long enough to be seen waiting, on the screen and by a partner's system. */
    private const WAIT_SECONDS = 45;

    private const BATCH = 200;

    public function handle(SandboxOrderService $sandbox): int
    {
        $orders = Order::query()
            ->where('is_test', true)
            ->where('updated_at', '<=', now()->subSeconds(self::WAIT_SECONDS))
            ->where(fn ($q) => $q
                ->where('delivery_status', DeliveryStatus::Pending->value)
                // Its own job sends it; this is for a job that was lost.
                ->orWhere(fn ($q) => $q->where('delivery_status', DeliveryStatus::NotStarted->value)
                    ->where(fn ($q) => $q->whereNull('fulfil_not_before')->orWhere('fulfil_not_before', '<=', now()->subMinute())))
                ->orWhere(fn ($q) => $q->where('delivery_status', DeliveryStatus::Failed->value)
                    ->whereHas('sandbox', fn ($s) => $s->where('scenario', SandboxScenario::FailedRefunded->value))
                    ->whereNot(fn ($c) => $c->compensated())))
            ->whereHas('sandbox')
            ->with('sandbox')
            ->orderBy('id')
            ->limit(self::BATCH)
            ->get();

        foreach ($orders as $order) {
            try {
                $sandbox->advance($order);
            } catch (Throwable $e) {
                Log::warning('A test order could not be moved on', ['order_id' => $order->id, 'exception' => $e->getMessage()]);
            }
        }

        $this->info("Moved {$orders->count()} test order(s) on.");

        return self::SUCCESS;
    }
}
