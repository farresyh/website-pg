<?php

namespace App\Http\Requests\Middleware;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PaymentMethodController::updateWindow: how long a payment on this method
 * may be paid, and how long its QR lives when we show it ourselves (ADR-022
 * 2026-12-14 second addendum, decisions 1 and 9). The QR must end before the
 * window, so the gateway's answer settles every order after its QR.
 */
class UpdatePaymentMethodWindowRequest extends FormRequest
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
        $windowSeconds = 60 * (int) $this->input('payable_minutes');

        return [
            'payable_minutes' => ['required', 'integer', 'min:5', 'max:120'],
            'qr_lifetime_seconds' => ['present', 'nullable', 'integer', 'min:60', 'max:1800', 'lt:'.$windowSeconds],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['qr_lifetime_seconds.lt' => 'The QR must end before the payment window does.'];
    }
}
