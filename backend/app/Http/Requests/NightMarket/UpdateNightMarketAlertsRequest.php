<?php

namespace App\Http\Requests\NightMarket;

use Illuminate\Foundation\Http\FormRequest;

/** ADR-141 decision 26: the verified email's "Email me when Night Market opens" switch. */
class UpdateNightMarketAlertsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'email' => ['required', 'boolean'],
        ];
    }
}
