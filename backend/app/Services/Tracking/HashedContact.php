<?php

namespace App\Services\Tracking;

use App\Models\Order;
use App\Models\TrackingCredential;
use App\Services\Region\Region;

/**
 * ADR-151 2026-12-31 addendum, H2: a buyer's email and phone as Meta and
 * TikTok match them, SHA-256 in lowercase hex. Made here only, at send time;
 * it holds no readable contact and is never stored.
 *
 * The two vendors hash a different phone string: Meta the digits with the
 * country code, TikTok the same digits after a `+` (E.164).
 */
final readonly class HashedContact
{
    private function __construct(
        public ?string $email,
        public ?string $phoneDigits,
        public ?string $phoneE164,
    ) {}

    /**
     * The one rule for whose contact may go: an order placed since the brand's
     * switch went on (H3, so its tick covered the policy that names this), and
     * Malaysian for now (H5). Null otherwise, or when there is no contact.
     */
    public static function ofOrder(Order $order, TrackingCredential $credentials): ?self
    {
        $from = $credentials->hashed_contact_from;
        if ($from === null || $order->created_at === null || $order->created_at->lt($from) || $order->regionEnum() !== Region::MY) {
            return null;
        }

        $email = mb_strtolower(trim((string) $order->customer_email));
        $msisdn = (string) $order->customer_phone_msisdn;
        if ($email === '' && $msisdn === '') {
            return null;
        }

        return new self(
            email: $email === '' ? null : hash('sha256', $email),
            phoneDigits: $msisdn === '' ? null : hash('sha256', $msisdn),
            phoneE164: $msisdn === '' ? null : hash('sha256', '+'.$msisdn),
        );
    }
}
