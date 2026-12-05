<?php

namespace App\Http\Requests\Middleware;

use Illuminate\Foundation\Http\FormRequest;

/** ADR-022 2026-12-04 addendum, decision 25: "alert if not settled after N days". */
class UpdatePaymentGatewaySettlementAlertRequest extends FormRequest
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
            'settlement_alert_days' => ['required', 'integer', 'min:1', 'max:60'],
        ];
    }
}
