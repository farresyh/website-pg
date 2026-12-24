<?php

namespace App\Http\Requests\PekanClip;

use Illuminate\Foundation\Http\FormRequest;

/** ADR-148 Y10: marks a clipper as a test account, which reaches a platform before it opens. */
class MarkTestClipperRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['is_test' => ['required', 'boolean']];
    }
}
