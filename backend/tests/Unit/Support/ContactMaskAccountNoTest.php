<?php

namespace Tests\Unit\Support;

use App\Support\ContactMask;
use PHPUnit\Framework\TestCase;

/** ADR-152 decision 9: a bank account shows its last four digits only. */
class ContactMaskAccountNoTest extends TestCase
{
    public function test_an_account_number_keeps_its_last_four_digits(): void
    {
        $this->assertSame('••••6789', ContactMask::accountNo('1641-2345 6789'));
        $this->assertSame('••••12', ContactMask::accountNo('12'));
        $this->assertNull(ContactMask::accountNo(''));
        $this->assertNull(ContactMask::accountNo(null));
    }
}
