<?php

namespace App\Http\Requests\Middleware;

use App\Models\RegionSetting;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** ADR-154 decision 6 and the 2026-12-13 quote addendum, decisions 2 and 7: a region's quote source and buffer. */
class UpdateRegionSettingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'quote_source' => ['required', Rule::in(RegionSetting::SOURCES)],
            'buffer_bps' => ['required', 'integer', 'min:0', 'max:500'],
        ];
    }
}
