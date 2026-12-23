<?php

namespace App\Http\Requests\Onboarding;

use App\Models\PartnerApplication;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** ADR-133 decision 3: the public stage-1 form. No document; one consent box. */
class StoreStageOneRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'applicant_type' => ['required', Rule::in([PartnerApplication::TYPE_COMPANY, PartnerApplication::TYPE_INDIVIDUAL])],
            'owner_name' => ['required', 'string', 'max:255'],
            'business_name' => ['nullable', 'required_if:applicant_type,'.PartnerApplication::TYPE_COMPANY, 'string', 'max:255'],
            'email' => ['required', 'email:rfc', 'max:255'],
            'phone' => ['required', 'string', 'max:30'],
            // ADR-133 2026-12-23 addendum, decision 2: every sign-up is self-serve, with a password.
            'password' => ['required', 'string', 'min:8', 'max:255', 'confirmed'],
            'consent' => ['accepted'],
            'turnstile_token' => ['required', 'string', 'max:2048'],
        ];
    }
}
