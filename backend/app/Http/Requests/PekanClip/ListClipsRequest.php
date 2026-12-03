<?php

namespace App\Http\Requests\PekanClip;

use Illuminate\Foundation\Http\FormRequest;

/** ADR-148 W10: the PekanClip panel's clip list, optionally one campaign's or one clipper's. */
class ListClipsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'campaign_id' => ['sometimes', 'integer', 'exists:campaigns,id'],
            'clipper_id' => ['sometimes', 'integer', 'exists:clippers,id'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}
