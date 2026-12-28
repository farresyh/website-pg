<?php

namespace App\Http\Requests\Affiliate;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * ADR-059 59c: an affiliate edits only its own contact details here.
 * `business_name` / `email` (the login) are admin-controlled and not accepted.
 */
class UpdateAffiliateProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'contact_name' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:32'],
            // ADR-159 2026-12-29 addendum: UpdateAffiliateBankRequest's, behind an emailed code.
            'bank_name' => ['prohibited'],
            'bank_account_no' => ['prohibited'],
            'bank_account_holder' => ['prohibited'],
        ];
    }

    /**
     * A page opened before the bank details got their own form still sends them here.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['*.prohibited' => 'Bank details have their own form now. Reload this page.'];
    }
}
