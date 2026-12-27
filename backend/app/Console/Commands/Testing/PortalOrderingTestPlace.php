<?php

namespace App\Console\Commands\Testing;

use App\Models\Reseller;
use App\Services\Reseller\PortalOrdering;
use App\Services\Reseller\PortalOrderRefusedException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Queue;

/**
 * Test-only: one portal order in its own process, for
 * tests/Concurrency/PortalOrderingConcurrencyTest.php. Both processes wait for
 * `startAt` (a unix time) so they really meet. The queue is faked: what is
 * proven is the wallet, not delivery.
 */
#[Signature('app:portal-order-test-place {resellerId} {productCode} {maxPriceSen} {idempotencyKey} {startAt} {resultFile}')]
#[Description('Test-only: place one portal order and write the outcome to a result file.')]
class PortalOrderingTestPlace extends Command
{
    public function handle(PortalOrdering $ordering): int
    {
        abort_unless(app()->environment('testing'), 403);
        Queue::fake();
        $reseller = Reseller::query()->findOrFail((int) $this->argument('resellerId'));

        while (microtime(true) < (float) $this->argument('startAt')) {
            usleep(500);
        }

        try {
            $result = $ordering->place($reseller, $this->argument('productCode'), '123456789', null, (int) $this->argument('maxPriceSen'), $this->argument('idempotencyKey'), true);
            $outcome = ($result->wasReplay ? 'replay:' : 'placed:').$result->order->order_number;
        } catch (PortalOrderRefusedException $e) {
            $outcome = 'refused:'.$e->errorCode;
        }
        file_put_contents($this->argument('resultFile'), $outcome);

        return self::SUCCESS;
    }
}
