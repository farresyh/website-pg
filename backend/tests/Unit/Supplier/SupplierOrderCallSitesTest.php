<?php

namespace Tests\Unit\Supplier;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * ADR-102 2026-11-24 addendum, decision 3 (F6): a reference is registered
 * where fulfill() and claimLeg() set it, before the supplier call. A new
 * caller of createOrder() would send references the webhooks can't trace,
 * so it must be added here deliberately, with its registry write.
 */
class SupplierOrderCallSitesTest extends TestCase
{
    private const ALLOWED = [
        // A plain order, registered in phase 1 of fulfill().
        'Services/Fulfillment/OrderFulfillmentService.php' => 1,
        // A combo leg, registered in claimLeg().
        'Services/Fulfillment/ComboFulfillment.php' => 1,
        // Wraps the adapter the two calls above resolve.
        'Services/Supplier/CircuitBreakingSupplierAdapter.php' => 1,
        // DEVTEST- references with no order: never registered, answered 404.
        'Http/Controllers/Middleware/DeveloperToolController.php' => 1,
        'Console/Commands/Smoke/DigiflazzSmokeTest.php' => 1,
        'Console/Commands/Smoke/GamevionSmokeTest.php' => 1,
    ];

    public function test_only_the_known_call_sites_send_an_order_to_a_supplier(): void
    {
        $app = dirname(__DIR__, 3).'/app/';
        $found = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($app)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $count = substr_count(file_get_contents($file->getPathname()), '->createOrder(');

            if ($count > 0) {
                $found[substr($file->getPathname(), strlen($app))] = $count;
            }
        }

        ksort($found);
        $allowed = self::ALLOWED;
        ksort($allowed);

        $this->assertSame($allowed, $found);
    }
}
