<?php

namespace App\Support;

/**
 * ADR-065: the single server-side masking implementation for the guest
 * order-status view (`TrackOrderController` + `OrderStatusUpdated`).
 *
 * The full `customer_*` values never leave the backend on that surface —
 * the `order_number` is only proof-of-ownership (ADR-011), so a forwarded
 * status link must not hand a stranger usable contact details. Masked
 * output is a recognition aid for the buyer, who typed these at checkout.
 *
 * Not an Eloquent accessor and not applied on the model — every other
 * path (admin, checkout, fulfilment, notifications, ledger) keeps the
 * raw values.
 */
final class ContactMask
{
    /** `John Doe` -> `John D.`; a single-token name is returned as-is. */
    public static function name(?string $name): ?string
    {
        $name = trim((string) $name);

        if ($name === '') {
            return null;
        }

        $parts = preg_split('/\s+/', $name) ?: [$name];

        if (count($parts) === 1) {
            return $parts[0];
        }

        $last = end($parts);

        return $parts[0].' '.mb_strtoupper(mb_substr($last, 0, 1)).'.';
    }

    /**
     * ADR-125 decision 38: a login identifier, masked by its value (the
     * schema may change after the order). An email masks like email(); a
     * username keeps its first and last two characters, and anything of 4
     * characters or fewer is masked whole.
     */
    public static function identifier(?string $value): ?string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        if (str_contains($value, '@')) {
            return self::email($value);
        }

        $length = mb_strlen($value);

        return $length <= 4
            ? str_repeat('•', $length)
            : mb_substr($value, 0, 2).'••••'.mb_substr($value, -2);
    }

    /** `john@gmail.com` -> `j••••@gmail.com`. */
    public static function email(?string $email): ?string
    {
        $email = trim((string) $email);

        if ($email === '' || ! str_contains($email, '@')) {
            return $email === '' ? null : $email;
        }

        [$local, $domain] = explode('@', $email, 2);
        $first = mb_substr($local, 0, 1);

        return $first.'••••@'.$domain;
    }

    /** A bank account number -> `••••6789`, its last four digits only (ADR-152 decision 9). */
    public static function accountNo(?string $accountNo): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $accountNo) ?: trim((string) $accountNo);

        return $digits === '' ? null : '••••'.mb_substr($digits, -4);
    }

    /** `0123456789` -> `01•-•••-•789`; keeps the leading 2 and trailing 3 digits. */
    public static function phone(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone) ?? '';

        if ($digits === '') {
            return null;
        }

        if (mb_strlen($digits) <= 5) {
            return str_repeat('•', mb_strlen($digits));
        }

        return mb_substr($digits, 0, 2).'•-•••-•'.mb_substr($digits, -3);
    }
}
