<?php

namespace App\Http\Requests\Clipper;

use Illuminate\Foundation\Http\FormRequest;

/** Security review 2026-12-06: the one-time code from a platform's connect callback and the nonce that started it. */
class ClipperConnectFinishRequest extends FormRequest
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
