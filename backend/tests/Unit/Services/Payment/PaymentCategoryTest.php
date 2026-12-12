<?php

namespace Tests\Unit\Services\Payment;

use App\Services\Payment\PaymentCategory;
use PHPUnit\Framework\TestCase;

/** ADR-022 2026-12-11 PayLater addendum, decision 10: one place names a category and orders the checkout's groups. */
class PaymentCategoryTest extends TestCase
{
    public function test_labels_and_order(): void
    {
        $this->assertSame('e-Wallet', PaymentCategory::labelFor('ewallet'));
        $this->assertSame('PayLater', PaymentCategory::labelFor('paylater'));
        $this->assertSame('Voucher', PaymentCategory::labelFor('voucher'));
        $this->assertSame(['fpx', 'duitnow_qr', 'ewallet', 'paylater', 'card'], array_map(fn (PaymentCategory $c) => $c->value, PaymentCategory::cases()));
        $this->assertSame("CASE category WHEN 'fpx' THEN 0 WHEN 'duitnow_qr' THEN 1 WHEN 'ewallet' THEN 2 WHEN 'paylater' THEN 3 WHEN 'card' THEN 4 ELSE 5 END", PaymentCategory::orderSql());
    }
}
