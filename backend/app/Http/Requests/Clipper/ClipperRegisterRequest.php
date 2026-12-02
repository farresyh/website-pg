<?php

namespace App\Http\Requests\Clipper;

use App\Support\PhoneNumber;
use Illuminate\Foundation\Http\FormRequest;

/** ADR-148 decisions 7, 16, 19: a short profile, self-declared 18+, the Terms and cross-border consent. */
class ClipperRegisterRequest extends FormRequest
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
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['required', 'string', 'max:32', function (string $attribute, mixed $value, \Closure $fail) {
                if (PhoneNumber::normalize(is_string($value) ? $value : null) === null) {
                    $fail('Enter a phone number with its country code.');
                }
            }],
            // ADR-148 consent addendum C8: TikTok's consent names Malaysia and Indonesia only.
            'country' => ['required', 'string', 'in:MY,ID'],
            'language' => ['required', 'in:ms,id,en'],
            'date_of_birth' => ['required', 'date', 'after:1900-01-01', 'before_or_equal:'.now()->subYears(18)->toDateString()],
            'accept_terms' => ['accepted'],
            'consent_cross_border' => ['accepted'],
            'turnstile_token' => ['required', 'string', 'max:2048'],
        ];
    }

    public function messages(): array
    {
        return [
            'date_of_birth.before_or_equal' => 'PekanClip is for people aged 18 and over.',
            'country.in' => 'PekanClip is open to people living in Malaysia or Indonesia.',
        ];
    }
}
