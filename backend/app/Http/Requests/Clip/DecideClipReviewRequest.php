<?php

namespace App\Http\Requests\Clip;

use Illuminate\Foundation\Http\FormRequest;

/** ADR-148 decisions 11, 12: approve or reject, with the evidence. */
class DecideClipReviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'decision' => ['required', 'in:approve,reject'],
            'reject_reason' => ['required_if:decision,reject', 'nullable', 'string', 'max:500'],
            'disclosure_label_seen' => ['required', 'boolean'],
            'screenshot' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ];
    }
}
