<?php

namespace App\Http\Requests\Clipper;

use App\Rules\PossiblePhone;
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
            // ADR-116 2026-12-13 addendum: read in the country chosen beside it (the clipper's own country by default).
            'phone' => ['required', 'string', 'max:32', new PossiblePhone($this->input('phone_country') ?? $this->input('country'))],
            'phone_country' => PossiblePhone::country(),
            // Consent addendum C8.
            'country' => ['required', 'string', 'in:MY,ID'],
            'language' => ['required', 'in:ms,id,en'],
        ];
    }
}
