<?php

namespace Tests\Concerns;

use App\Support\PhoneNumber;

/**
 * ADR-116 2026-12-13 addendum: a test that writes an order or voucher row
 * directly (not through OrderFactory or VoucherService) gives it the read
 * number those seams would, for a Malaysian checkout.
 */
trait ReadsCustomerPhone
{
    /** @param  array<string, mixed>  $attributes */
    protected static function readPhone(array $attributes): array
    {
        return $attributes + ['customer_phone_msisdn' => PhoneNumber::canonical($attributes['customer_phone'] ?? null, 'MY')];
    }
}
