<?php

namespace App\Console\Commands\Testing;

use App\Models\SupplierReference;
use App\Services\Fulfillment\OrderFulfillmentService;
use App\Services\Supplier\SupplierOutcome;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Test-only helper, same pattern as OrderFinalizePendingDeliveryTestFinalize:
 * a separate OS process delivering a supplier Success for a superseded
 * reference (ADR-102 2026-11-24 addendum), so it races a fulfill() for real.
 */
#[Signature('app:supplier-reference-test-superseded {supplierId} {reference} {resultFile}')]
#[Description('Test-only: record a supplier Success for a superseded reference and write the outcome to a result file.')]
class SupplierReferenceTestSuperseded extends Command
{
    public function handle(OrderFulfillmentService $fulfillment): int
    {
        $sent = SupplierReference::lookup((int) $this->argument('supplierId'), (string) $this->argument('reference'));

        $superseded = $sent !== null && $fulfillment->recordSupersededResult($sent, SupplierOutcome::Success, ['status' => 'Sukses', 'price' => 1]);
        file_put_contents($this->argument('resultFile'), $superseded ? 'recorded' : 'not-superseded');

        return self::SUCCESS;
    }
}
