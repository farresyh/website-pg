<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * ADR-151 decision 4: the one rule for a tracking ID (GA4 measurement ID,
 * Meta pixel ID, TikTok pixel ID), used by the admin's SEO settings and the
 * affiliate portal alike. Before it, the admin side only capped the length.
 *
 * The ID reaches a vendor loader on every page of the brand, so this is a
 * charset gate (letters, digits, `.`, `_`, `-`, up to 64), not a format
 * check: vendor ID shapes drift, and a strict pattern is a latent support
 * ticket. The storefront re-checks the same pattern before loading
 * (`TRACKING_ID_PATTERN`).
 */
class PixelId implements ValidationRule
{
    public const PATTERN = '/^[A-Za-z0-9._-]{1,64}$/';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || preg_match(self::PATTERN, $value) !== 1) {
            $fail('Use only letters, digits, dot, dash and underscore (up to 64).');
        }
    }
}
