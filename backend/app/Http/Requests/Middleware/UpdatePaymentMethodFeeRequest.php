<?php

namespace App\Http\Requests\Middleware;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PaymentMethodController::updateFee — extracted from an inline
 * $request->validate() 2026-08-21 to match this project's own
 * FormRequest-per-mutating-route convention (AGENTS.md).
 */
class UpdatePaymentMethodFeeRequest extends FormRequest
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
            // lt:100: the fee is grossed up over (100 − rate) (ADR-024 2026-11-01 addendum).
            'percentage_rate' => ['required', 'numeric', 'min:0', 'lt:100'],
            'flat_fee_minor' => ['required', 'integer', 'min:0'],
            // ADR-022 2026-12-11 PayLater addendum, decision 6: the least fee base, in sen; 0 = none.
            'min_order_minor' => ['required', 'integer', 'min:0', 'max:10000000'],
            // ADR-154 2026-12-14 addendum, decision 4, in the method's currency: optional, so the MYR form is unchanged.
            'min_fee_minor' => ['sometimes', 'integer', 'min:0', 'max:10000000'],
            'max_order_minor' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000000000'],
            'fee_bands' => ['sometimes', 'nullable', 'array', 'max:5'],
            'fee_bands.*.from_minor' => ['required', 'integer', 'min:1', 'distinct'],
            'fee_bands.*.percentage_rate' => ['required', 'numeric', 'min:0', 'lt:100'],
            'fee_bands.*.flat_fee_minor' => ['required', 'integer', 'min:0'],
        ];
    }
}
