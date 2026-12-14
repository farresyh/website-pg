<?php

namespace App\Services\Payment;

/**
 * ADR-022 2026-12-04 addendum, decision 14: where a payment method is
 * offered. Each `payment_methods` row carries one switch per surface
 * (`offered_<value>`), edited in Middleware, so switching a method on for
 * the storefront never makes it the reseller bot's top-up default.
 */
enum PaymentSurface: string
{
    case Storefront = 'storefront';
    case Membership = 'membership';
    case ResellerTopup = 'reseller_topup';

    public function column(): string
    {
        return 'offered_'.$this->value;
    }

    /** ADR-022 2026-12-14 second addendum, decision 9: only the storefront shows our own QR (the order status page). */
    public function showsQr(): bool
    {
        return $this === self::Storefront;
    }
}
