<?php

namespace App\Http\Requests\PekanClip;

use Illuminate\Foundation\Http\FormRequest;

/** ADR-148 S5, W5: why a clipper is suspended or closed (kept on the clipper, shown on the worklist). */
class SuspendClipperRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'min:3', 'max:255']];
    }
}
