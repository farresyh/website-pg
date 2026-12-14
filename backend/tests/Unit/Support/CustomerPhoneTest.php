<?php

namespace Tests\Unit\Support;

use App\Support\CustomerPhone;
use PHPUnit\Framework\TestCase;

class CustomerPhoneTest extends TestCase
{
    public function test_typed_keeps_the_raw_value_and_reads_it_in_its_country(): void
    {
        $phone = CustomerPhone::typed('9123 4567', 'SG');

        $this->assertSame('9123 4567', $phone->raw);
        $this->assertSame('6591234567', $phone->msisdn);
    }

    public function test_blank_is_no_phone(): void
    {
        $this->assertNull(CustomerPhone::typed(null, 'MY'));
        $this->assertNull(CustomerPhone::typed('  ', 'MY'));
    }

    public function test_an_unreadable_number_keeps_its_raw_value_without_a_canonical_one(): void
    {
        $phone = CustomerPhone::typed('12', 'MY');

        $this->assertSame('12', $phone->raw);
        $this->assertNull($phone->msisdn);
    }

    public function test_stored_rebuilds_without_reading_again(): void
    {
        $phone = CustomerPhone::stored('6591234567', '6591234567');

        $this->assertSame('6591234567', $phone->msisdn);
        $this->assertNull(CustomerPhone::stored(null, null));
    }
}
