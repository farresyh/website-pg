<?php

namespace Tests\Unit\Pricing;

use App\Services\Pricing\PricingBasis;
use PHPUnit\Framework\TestCase;

/**
 * ADR-141 decision 27: the admin order screen labels every pricing basis.
 * An unknown basis used to fall through to "Standard", so a new case here
 * must be added to the admin's `PricingBasis` type, whose
 * `PRICING_BASIS_TAGS` Record then fails tsc until it has a label.
 */
class PricingBasisLabelsTest extends TestCase
{
    public function test_every_basis_is_in_the_admin_type(): void
    {
        $source = file_get_contents(__DIR__.'/../../../../admin/src/lib/orders.ts');
        $this->assertNotFalse($source);
        $this->assertSame(1, preg_match('/export type PricingBasis = ([^;]+);/', $source, $match));

        preg_match_all('/"([a-z-]+)"/', $match[1], $values);
        $this->assertEqualsCanonicalizing(array_column(PricingBasis::cases(), 'value'), $values[1]);
    }
}
