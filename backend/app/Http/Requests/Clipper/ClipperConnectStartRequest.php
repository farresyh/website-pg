<?php

namespace App\Http\Requests\Clipper;

use Illuminate\Foundation\Http\FormRequest;

/** Security review 2026-12-06: the tab's nonce, which a platform connect must be finished with (as Google's, M5). */
class ClipperConnectStartRequest extends FormRequest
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
