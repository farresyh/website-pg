<?php

namespace App\Http\Requests\Middleware;

use Illuminate\Foundation\Http\FormRequest;

/** ADR-022 2026-12-04 addendum, decision 14: where a payment method is offered. */
class UpdatePaymentMethodSurfacesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'offered_storefront' => ['required', 'boolean'],
            'offered_membership' => ['required', 'boolean'],
            'offered_reseller_topup' => ['required', 'boolean'],
        ];
    }
}
