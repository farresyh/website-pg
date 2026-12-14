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
        $this->assertSame(['fpx', 'duitnow_qr', 'qr', 'ewallet', 'paylater', 'card'], array_map(fn (PaymentCategory $c) => $c->value, PaymentCategory::cases()));
        $this->assertSame("CASE category WHEN 'fpx' THEN 0 WHEN 'duitnow_qr' THEN 1 WHEN 'qr' THEN 2 WHEN 'ewallet' THEN 3 WHEN 'paylater' THEN 4 WHEN 'card' THEN 5 ELSE 6 END", PaymentCategory::orderSql());
    }
}
