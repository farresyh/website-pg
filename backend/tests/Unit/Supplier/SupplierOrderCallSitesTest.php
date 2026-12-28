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
        // Digiflazz's own test product: DEVTEST- references with no order, never registered.
        'Services/Supplier/Digiflazz/DigiflazzTestOrders.php' => 1,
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

    /**
     * ADR-018 2026-12-27 addendum: delivery code asks forOrder(), which keeps
     * a test order away from a real supplier. for() cannot know.
     */
    public function test_delivery_code_never_picks_an_adapter_without_the_order(): void
    {
        $services = dirname(__DIR__, 3).'/app/Services/';
        $found = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($services)) as $file) {
            if ($file->getExtension() === 'php'
                && preg_match('/(adapters?|factory|SupplierAdapterFactory::class\))\s*->(for|make)\(/i', file_get_contents($file->getPathname()))) {
                $found[] = substr($file->getPathname(), strlen($services));
            }
        }

        // Reads a supplier's balance; there is no order.
        $this->assertSame(['Supplier/SupplierBalanceReader.php'], $found);
    }
}
