<?php

namespace App\Http\Requests\Onboarding;

use Illuminate\Foundation\Http\FormRequest;

/** ADR-133 2026-12-23 addendum, decision 3: a new password for an unpaid self-serve application, from its emailed link. */
class SetOnboardingPasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['password' => ['required', 'string', 'min:8', 'max:255', 'confirmed']];
    }
}
