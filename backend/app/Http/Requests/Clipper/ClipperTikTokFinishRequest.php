<?php

namespace App\Http\Requests\Clipper;

use Illuminate\Foundation\Http\FormRequest;

/** Security review 2026-12-06: the one-time code from the TikTok callback and the nonce that started it. */
class ClipperTikTokFinishRequest extends FormRequest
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
