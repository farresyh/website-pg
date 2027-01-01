<?php

namespace App\Mcp\Tools;

use App\Http\Controllers\Middleware\OffAtSupplierController;
use App\Models\DigiflazzSellerRun;
use App\Models\PendingPriceChange;
use App\Models\PriceSyncRun;
use App\Models\Supplier;
use App\Services\Dashboard\DashboardService;
use App\Services\Ops\HealthChecks;
use App\Services\Supplier\SupplierBufferService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;

#[Description('How the store is running right now: backend health, each supplier (balance, low-balance flag, circuit breaker, the low-balance buffer: required and urgent levels over the busiest hours), the last price sync, packages off at the supplier, pending price changes, and the last seller optimizer runs. Money is the supplier\'s own currency unless a field says MYR.')]
class OperationsStatus extends AdminTool
{
    protected function answer(Request $request): array
    {
        $buffers = app(SupplierBufferService::class);
        $lastSync = PriceSyncRun::query()->latest()->first();

        return [
            'backend' => app(HealthChecks::class)->run(),
            'dashboard' => app(DashboardService::class)->health(),
            'supplier_buffers' => Supplier::query()->where('is_active', true)->apiBacked()->orderBy('name')->get()
                ->map(fn (Supplier $s) => ($b = $buffers->assess($s)) === null ? null : ['supplier' => $s->name, 'currency' => $s->currency, ...$b->toArray()])
                ->filter()->values()->all(),
            'price_sync' => [
                'last_status' => $lastSync?->status,
                'last_at' => ($lastSync?->finished_at ?? $lastSync?->created_at)?->toIso8601String(),
                'off_at_supplier' => OffAtSupplierController::countAtSupplier(),
                'pending_price_changes' => PendingPriceChange::query()->where('status', 'pending')->count(),
            ],
            'seller_optimizer_runs' => DigiflazzSellerRun::query()->latest('id')->limit(5)
                ->get(['id', 'mode', 'trigger', 'scope', 'status', 'stop_reason', 'skus_read', 'switches', 'skips', 'price_mismatches', 'estimated_monthly_saving_sen', 'saved_monthly_saving_sen', 'started_at', 'finished_at'])
                ->toArray(),
        ];
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
