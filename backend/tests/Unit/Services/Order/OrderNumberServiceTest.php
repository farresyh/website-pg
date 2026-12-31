<?php

namespace Tests\Unit\Services\Order;

use App\Services\Order\OrderNumberService;
use PHPUnit\Framework\TestCase;

class OrderNumberServiceTest extends TestCase
{
    public function test_generates_an_order_number_with_the_expected_prefix(): void
    {
        $service = new OrderNumberService;

        $this->assertMatchesRegularExpression('/^PG-[A-Z0-9]{12}$/', $service->generate());
    }

    /** They are read off a screen and typed by hand: 0/O and 1/I/L look the same. */
    public function test_a_new_number_has_no_characters_that_look_alike(): void
    {
        $service = new OrderNumberService;

        for ($i = 0; $i < 200; $i++) {
            $this->assertDoesNotMatchRegularExpression('/[01OIL]/', substr($service->generate(), 3));
        }
    }

    public function test_generates_unique_order_numbers_across_calls(): void
    {
        $service = new OrderNumberService;

        $this->assertNotSame($service->generate(), $service->generate());
    }
}
