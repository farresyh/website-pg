<?php

namespace App\Http\Requests\Affiliate;

use Illuminate\Foundation\Http\FormRequest;

/** ADR-149: the portal Reports range (KL dates, both inclusive) and Compare mode. */
class AffiliateReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'from' => ['nullable', 'string'],
            'to' => ['nullable', 'string'],
            'compare' => ['nullable', 'in:previous,month_to_date'],
        ];
    }
}
