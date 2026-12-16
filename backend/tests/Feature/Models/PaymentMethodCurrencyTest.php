<?php

namespace Tests\Feature\Models;

use App\Models\PaymentMethod;
use App\Services\Payment\PaymentSurface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** ADR-154 2026-12-14 addendum, decision 4: a payment method row is per method and currency. */
class PaymentMethodCurrencyTest extends TestCase
{
    use RefreshDatabase;

    private function method(array $overrides): PaymentMethod
    {
        return PaymentMethod::query()->create(array_merge([
            'label' => 'PayNow', 'category' => 'qr', 'gateway' => 'hitpay', 'is_active' => true,
            'percentage_rate' => 0.9, 'flat_fee_minor' => 0, 'offered_storefront' => true,
        ], $overrides));
    }

    public function test_an_myr_checkout_never_reaches_a_method_in_another_currency(): void
    {
        $this->method(['channel_code' => 'paynow_a', 'method_key' => 'paynow', 'currency' => 'SGD']);

        $this->assertFalse(PaymentMethod::chargeableForChannel('paynow_a', PaymentSurface::Storefront, 'MYR')->exists());
        $this->assertTrue(PaymentMethod::chargeableForChannel('paynow_a', PaymentSurface::Storefront, 'SGD')->exists());
        $this->assertSame(0, PaymentMethod::query()->offered(PaymentSurface::Storefront, 'MYR')->count());
        $this->assertSame(1, PaymentMethod::query()->offered(PaymentSurface::Storefront, 'SGD')->count());
    }

    /** On production (methods already present) the migration adds PayNow, QR Ph and GCash on HitPay, off. */
    public function test_the_migration_adds_the_foreign_methods_off_with_hitpays_rates(): void
    {
        DB::table('payment_methods')->truncate();
        $this->method(['channel_code' => 'fpx', 'method_key' => 'fpx', 'gateway' => 'chip']);
        DB::table('payment_methods')->whereIn('channel_code', ['paynow_a', 'qrph_a', 'gcash_a'])->delete();

        $migration = require database_path('migrations/2026_12_14_110000_payment_methods_per_currency.php');
        $migration->down();
        $migration->up();

        $rows = PaymentMethod::query()->whereIn('channel_code', ['paynow_a', 'qrph_a', 'gcash_a'])->orderBy('channel_code')->get();
        $this->assertSame(['gcash_a', 'paynow_a', 'qrph_a'], $rows->pluck('channel_code')->all());
        $this->assertSame(['PHP', 'SGD', 'PHP'], $rows->pluck('currency')->all());
        $this->assertFalse($rows->contains('is_active', true));
        $this->assertSame([0, 20, 2000], $rows->pluck('min_fee_minor')->all());
        $this->assertSame([null, 500000, 6500000], $rows->pluck('max_order_minor')->all());
        $this->assertEquals([['from_minor' => 10000, 'percentage_rate' => 0.65, 'flat_fee_minor' => 30]], $rows[1]->fee_bands);
        $this->assertSame('MYR', PaymentMethod::query()->where('channel_code', 'fpx')->value('currency'));
    }
}
