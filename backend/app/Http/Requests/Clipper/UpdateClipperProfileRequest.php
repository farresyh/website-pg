<?php

namespace App\Http\Requests\Clipper;

use App\Support\PhoneNumber;
use Illuminate\Foundation\Http\FormRequest;

/** ADR-148 G4, F10: what a clipper may change on their profile. Email and date of birth are read-only. */
class UpdateClipperProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('country'))) {
            $this->merge(['country' => strtoupper($this->input('country'))]);
        }
    }

    public function rules(): array
    {
        return [
            'display_name' => ['required', 'string', 'min:2', 'max:80'],
            'phone' => ['required', 'string', 'max:32', function (string $attribute, mixed $value, \Closure $fail) {
                if (PhoneNumber::normalize(is_string($value) ? $value : null) === null) {
                    $fail('Enter a phone number with its country code.');
                }
            }],
            // Consent addendum C8.
            'country' => ['required', 'string', 'in:MY,ID'],
            'language' => ['required', 'in:ms,id,en'],
        ];
    }
}
