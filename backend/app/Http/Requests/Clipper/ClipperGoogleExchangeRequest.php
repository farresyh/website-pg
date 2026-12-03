<?php

namespace App\Http\Requests\Clipper;

use Illuminate\Foundation\Http\FormRequest;

/** ADR-148 PR 7 (M5): the one-time code from the Google callback and the nonce that started it. */
class ClipperGoogleExchangeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:128'],
            'nonce' => ['required', 'string', 'min:16', 'max:128'],
        ];
    }
}
