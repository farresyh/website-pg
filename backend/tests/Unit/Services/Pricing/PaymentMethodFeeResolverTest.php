<?php

namespace Tests\Unit\Services\Pricing;

use App\Models\PaymentMethod;
use App\Services\Payment\PaymentSurface;
use App\Services\Pricing\FeeRounding;
use App\Services\Pricing\PaymentMethodFeeResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentMethodFeeResolverTest extends TestCase
{
    use RefreshDatabase;

    private function paymentMethod(array $overrides = []): PaymentMethod
    {
        return PaymentMethod::query()->create(array_merge([
            'channel_code' => 'CARDS',
            'label' => 'Card',
            'category' => 'card',
            'gateway' => 'chip',
            'is_active' => true,
            'percentage_rate' => 1.9,
            'flat_fee_minor' => 90,
        ], $overrides));
    }

    public function test_resolves_a_percentage_plus_flat_channel(): void
    {
        $this->paymentMethod();
        $resolver = app(PaymentMethodFeeResolver::class);

        $fee = $resolver->resolve('CARDS', PaymentSurface::Storefront, 'MYR');

        $this->assertSame(1.9, $fee->percentageRate);
        $this->assertSame(90, $fee->flatFeeMinor);
    }

    public function test_resolves_a_flat_only_channel(): void
    {
        $this->paymentMethod([
            'channel_code' => 'AMBANK_FPX',
            'label' => 'AmBank',
            'category' => 'fpx',
            'percentage_rate' => 0.0,
            'flat_fee_minor' => 210,
        ]);
        $resolver = app(PaymentMethodFeeResolver::class);

        $fee = $resolver->resolve('AMBANK_FPX', PaymentSurface::Storefront, 'MYR');

        $this->assertSame(0.0, $fee->percentageRate);
        $this->assertSame(210, $fee->flatFeeMinor);
    }

    public function test_throws_for_an_unknown_channel(): void
    {
        $resolver = app(PaymentMethodFeeResolver::class);

        $this->expectException(\RuntimeException::class);

        $resolver->resolve('BITCOIN', PaymentSurface::Storefront, 'MYR');
    }

    public function test_throws_for_an_inactive_channel(): void
    {
        $this->paymentMethod(['channel_code' => 'GRABPAY', 'category' => 'ewallet', 'is_active' => false]);
        $resolver = app(PaymentMethodFeeResolver::class);

        $this->expectException(\RuntimeException::class);

        $resolver->resolve('GRABPAY', PaymentSurface::Storefront, 'MYR');
    }

    /** PRD §16 item 180: a pending payment still resolves its switched-off method; a new charge does not. */
    public function test_channel_lookup_finds_an_inactive_method_but_chargeable_lookup_does_not(): void
    {
        $this->paymentMethod();
        $this->paymentMethod(['channel_code' => 'GRABPAY', 'category' => 'ewallet', 'is_active' => false]);

        $this->assertSame('chip', PaymentMethod::forChannel('GRABPAY')->value('gateway'));
        $this->assertNull(PaymentMethod::chargeableForChannel('GRABPAY', PaymentSurface::Storefront, 'MYR')->first());
        $this->assertSame('CARDS', PaymentMethod::chargeableForChannel('CARDS', PaymentSurface::Storefront, 'MYR')->value('channel_code'));
    }

    /** ADR-022 2026-12-04 addendum, decision 14: a method not offered on a surface takes no charge there. */
    public function test_a_method_charges_only_on_the_surfaces_it_is_offered_on(): void
    {
        $this->paymentMethod(['offered_reseller_topup' => false]);

        $this->assertNotNull(PaymentMethod::chargeableForChannel('CARDS', PaymentSurface::Storefront, 'MYR')->first());
        $this->assertNotNull(PaymentMethod::chargeableForChannel('CARDS', PaymentSurface::Membership, 'MYR')->first());
        $this->assertNull(PaymentMethod::chargeableForChannel('CARDS', PaymentSurface::ResellerTopup, 'MYR')->first());
        $this->assertNull(PaymentMethod::query()->offered(PaymentSurface::ResellerTopup, 'MYR')->first());

        $this->expectException(\RuntimeException::class);
        app(PaymentMethodFeeResolver::class)->resolve('CARDS', PaymentSurface::ResellerTopup, 'MYR');
    }

    /**
     * ADR-022 2026-11-14 addendum: a payment method is found by channel only
     * through PaymentMethod's scopes, and a started payment's gateway is read
     * from its own record, never looked up again.
     */
    public function test_no_code_looks_up_a_payment_method_or_its_gateway_outside_the_seam(): void
    {
        $model = realpath(app_path('Models/PaymentMethod.php'));
        $offenders = [];

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path()));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php' || $file->getRealPath() === $model) {
                continue;
            }

            $source = file_get_contents($file->getRealPath());
            if (preg_match("/PaymentMethod::(query\(\))?[^;]*(where|firstWhere|whereIn)\(\s*'channel_code'/s", $source)
                || preg_match("/exists\(\s*'payment_methods'/", $source)
                || preg_match("/forChannel\([^;]*->value\(\s*'gateway'/s", $source)) {
                $offenders[] = str_replace(base_path().'/', '', $file->getRealPath());
            }
        }

        $this->assertSame([], $offenders, 'Use PaymentMethod::forChannel()/chargeableForChannel(), ChargeablePaymentChannel, or the record\'s own gateway.');
    }

    /** Build-log 2026-12-11: each method takes its gateway's rounding. */
    public function test_a_method_takes_its_gateways_fee_rounding(): void
    {
        $this->paymentMethod();
        $this->paymentMethod(['channel_code' => 'tng_a', 'category' => 'ewallet', 'gateway' => 'hitpay', 'method_key' => 'tng']);
        $this->paymentMethod(['channel_code' => 'tng_b', 'category' => 'ewallet', 'gateway' => 'curlec', 'method_key' => 'tng_curlec']);
        $resolver = app(PaymentMethodFeeResolver::class);

        $this->assertSame(FeeRounding::HalfUp, $resolver->resolve('CARDS', PaymentSurface::Storefront, 'MYR')->rounding);
        $this->assertSame(FeeRounding::Down, $resolver->resolve('tng_a', PaymentSurface::Storefront, 'MYR')->rounding);
        $this->assertSame(FeeRounding::Up, $resolver->resolve('tng_b', PaymentSurface::Storefront, 'MYR')->rounding);
    }

    /** ADR-154 PR 7b addendum, point 14: the picker's answer is checkout's own calculation, per method. */
    public function test_each_offered_method_says_whether_it_takes_the_order_and_its_fee(): void
    {
        $method = fn (array $o) => $this->paymentMethod(array_merge(['category' => 'qr', 'gateway' => 'hitpay', 'offered_storefront' => true, 'currency' => 'SGD', 'percentage_rate' => 0.9, 'flat_fee_minor' => 0, 'min_fee_minor' => 20], $o));
        $method(['channel_code' => 'paynow_a', 'label' => 'PayNow', 'min_order_minor' => 50]);
        $method(['channel_code' => 'small_a', 'label' => 'Small', 'max_order_minor' => 510]);
        $method(['channel_code' => 'big_a', 'label' => 'Big', 'min_order_minor' => 1000]);
        $this->paymentMethod(['channel_code' => 'fpx_a', 'offered_storefront' => true]); // MYR: never in an SGD list

        $methods = collect(app(PaymentMethodFeeResolver::class)->eachOffered(500, PaymentSurface::Storefront, 'SGD'))->keyBy('channel_code');

        $this->assertSame(['big_a', 'paynow_a', 'small_a'], $methods->keys()->sort()->values()->all());
        // S$5.00 at 0.9% is below the S$0.20 minimum fee.
        $this->assertSame(['minor' => 20, 'currency' => 'SGD', 'display' => 'S$0.20'], $methods['paynow_a']['transaction_fee_money']);
        $this->assertFalse($methods['small_a']['fits'], 'S$5.20 with its fee is above its S$5.10 maximum');
        $this->assertFalse($methods['big_a']['fits'], 'below its S$10 minimum');
        $this->assertNull($methods['big_a']['transaction_fee_money']);
        $this->assertTrue($methods['paynow_a']['fits']);
    }
}
