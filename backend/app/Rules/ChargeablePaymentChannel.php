<?php

namespace App\Rules;

use App\Models\PaymentMethod;
use App\Services\Payment\PaymentSurface;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * PRD §16 item 180 / ADR-022 2026-11-14 addendum: a channel a new charge may
 * use. Asks `PaymentMethod::chargeableForChannel()`, so validation and the
 * charge itself share one definition of "chargeable", for one surface
 * (ADR-022 2026-12-04 addendum, decision 14).
 */
final class ChargeablePaymentChannel implements ValidationRule
{
    /** @param  string  $currency  the request's region's (ADR-154 2026-12-16 PR 7 addendum, point 3) */
    public function __construct(private readonly PaymentSurface $surface, private readonly string $currency) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! PaymentMethod::chargeableForChannel($value, $this->surface, $this->currency)->exists()) {
            $fail('validation.exists')->translate();
        }
    }
}
