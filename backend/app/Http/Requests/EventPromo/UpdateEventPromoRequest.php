<?php

namespace App\Http\Requests\EventPromo;

use Illuminate\Foundation\Http\FormRequest;

/** ADR-158 decision 3: the brand, the code and the payer never change; the percentage only until the first use (EventPromoService). */
class UpdateEventPromoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return EventPromoTermsRules::rules(required: false);
    }
}
