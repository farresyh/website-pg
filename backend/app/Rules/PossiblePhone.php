<?php

namespace App\Rules;

use App\Support\PhoneNumber;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * ADR-116 2026-12-13 addendum: a phone number that can be one in the country
 * chosen beside it (`PhoneNumber::canonical()`, so validation and storage read
 * it the same way). Every form with a country selector pairs this with
 * `PossiblePhone::country()` on its country field.
 */
final class PossiblePhone implements ValidationRule
{
    public function __construct(private readonly mixed $country) {}

    /** @return list<mixed> rules for the country field beside the phone */
    public static function country(): array
    {
        return ['nullable', 'string', Rule::in(PhoneNumber::countries())];
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $country = is_string($this->country) ? $this->country : null;

        if (! is_string($value) || PhoneNumber::canonical($value, $country) === null) {
            $fail('Enter a valid phone number for the country chosen.');
        }
    }
}
