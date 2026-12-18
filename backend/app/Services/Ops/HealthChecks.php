<?php

namespace App\Services\Ops;

use App\Services\Cache\PhpCodeCache;
use App\Services\Scheduling\SchedulerLiveness;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Throwable;

/**
 * The backend's own health, one place: `/api/health` (the uptime monitor's
 * target, HealthController) and the admin MCP server (ADR-155) both read it.
 *
 * `horizon` (2026-09-29 pre-release review): a reachable Redis doesn't
 * mean anything is working the queue. With Horizon down no order is
 * fulfilled and its own LongWait alert dies with it. Only checked when the
 * queue actually runs on Redis — sync/database drivers have no Horizon.
 *
 * `scheduler` (ADR-122): cron can stop, or one task can be held off by a
 * stuck lock, and nothing inside the app can alert on that.
 *
 * `php_code_cache` (ADR-066 2026-11-08 addendum): a full OPcache leaves the
 * site working and every API call about four times slower, which nothing
 * else reports.
 */
final class HealthChecks
{
    public function __construct(private readonly SchedulerLiveness $liveness, private readonly PhpCodeCache $codeCache) {}

    /** @return array{database: bool, queue: bool, horizon: bool, scheduler: bool, php_code_cache: bool} */
    public function run(): array
    {
        return [
            'database' => $this->safely(fn () => (bool) DB::connection()->getPdo()),
            'queue' => $this->safely(fn () => Queue::size() >= 0),
            'horizon' => config('queue.default') !== 'redis' || $this->safely(fn () => app(MasterSupervisorRepository::class)->all() !== []),
            // ADR-122: false when a critical scheduled task missed its due runs.
            'scheduler' => $this->safely(fn () => $this->liveness->criticalTasksHealthy()),
            'php_code_cache' => ! $this->codeCache->isFull(),
        ];
    }

    private function safely(callable $check): bool
    {
        try {
            return (bool) $check();
        } catch (Throwable) {
            return false;
        }
    }
}
