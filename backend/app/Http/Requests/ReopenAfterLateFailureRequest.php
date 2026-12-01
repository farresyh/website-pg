<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** ADR-102 2026-12-01 addendum: reopening a delivered order undoes money, so it is never a bare click. */
class ReopenAfterLateFailureRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'note' => ['required', 'string', 'max:255'],
        ];
    }
}
