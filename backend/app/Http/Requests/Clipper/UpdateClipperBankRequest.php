<?php

namespace App\Http\Requests\Clipper;

use Illuminate\Foundation\Http\FormRequest;

/** ADR-148 W2–W4: legal name and payout bank; SWIFT only for a bank outside Malaysia. */
class UpdateClipperBankRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['bank_country', 'swift_bic'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => strtoupper(trim($this->input($field)))]);
            }
        }
    }

    public function rules(): array
    {
        return [
            'legal_name' => ['required', 'string', 'min:2', 'max:150'],
            'bank_name' => ['required', 'string', 'min:2', 'max:100'],
            'bank_account_no' => ['required', 'string', 'regex:/^[0-9\s-]{5,40}$/'],
            'bank_account_holder' => ['required', 'string', 'min:2', 'max:150'],
            // C8: clippers live in Malaysia or Indonesia, and are paid to a bank in one of them.
            'bank_country' => ['required', 'in:MY,ID'],
            'swift_bic' => ['exclude_if:bank_country,MY', 'required', 'regex:/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/'],
        ];
    }

    public function messages(): array
    {
        return [
            'swift_bic.required' => 'A bank outside Malaysia needs its SWIFT/BIC code.',
            'swift_bic.regex' => 'A SWIFT/BIC code is 8 or 11 letters and digits.',
        ];
    }
}
