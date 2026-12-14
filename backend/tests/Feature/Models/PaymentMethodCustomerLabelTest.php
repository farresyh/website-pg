<?php

namespace Tests\Feature\Models;

use App\Models\PaymentMethod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** ADR-022 2026-12-11 PayLater addendum, decision 10: what a customer is told paid for an order. */
class PaymentMethodCustomerLabelTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_methods_own_label_or_the_categorys_name(): void
    {
        PaymentMethod::query()->create(['channel_code' => 'tng_b', 'method_key' => 'tng', 'label' => "Touch 'n Go eWallet", 'category' => 'ewallet', 'gateway' => 'curlec', 'is_active' => true, 'percentage_rate' => 1.5, 'flat_fee_minor' => 0]);
        PaymentMethod::query()->create(['channel_code' => 'tng_a', 'method_key' => 'tng', 'label' => "Touch 'n Go eWallet", 'category' => 'ewallet', 'gateway' => 'hitpay', 'is_active' => false, 'percentage_rate' => 1.9, 'flat_fee_minor' => 0]);

        // Never the admin's gateway suffix, even where one method has two gateways.
        $this->assertSame("Touch 'n Go eWallet", PaymentMethod::customerLabel('tng_b', 'ewallet'));
        // A full voucher cover keeps the picked channel; its category is the voucher.
        $this->assertSame('Voucher', PaymentMethod::customerLabel('tng_b', 'voucher'));
        $this->assertSame('DuitNow QR', PaymentMethod::customerLabel(null, 'duitnow_qr'));
        $this->assertNull(PaymentMethod::customerLabel('tng_b', null));
    }
}
