<?php

namespace App\Http\Requests\Clipper;

use Illuminate\Foundation\Http\FormRequest;

class ClipperSetPasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'token' => ['required', 'string'],
            'email' => ['required', 'email', 'max:255'],
            // The portal's rule (AffiliateSetPasswordRequest).
            'password' => ['required', 'string', 'min:8', 'max:255', 'confirmed'],
        ];
    }
}
