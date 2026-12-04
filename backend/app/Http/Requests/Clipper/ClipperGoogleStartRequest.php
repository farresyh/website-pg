<?php

namespace App\Http\Requests\Clipper;

use Illuminate\Foundation\Http\FormRequest;

/** ADR-148 PR 7 (M5): the browser's nonce, which the one-time code must be exchanged with. */
class ClipperGoogleStartRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['nonce' => ['required', 'string', 'min:16', 'max:128']];
    }
}
