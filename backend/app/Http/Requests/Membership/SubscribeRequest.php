<?php

namespace App\Http\Requests\Membership;

use App\Http\Requests\Tracking\TrackingContextRules;
use App\Rules\ChargeablePaymentChannel;
use App\Services\Payment\Chip\FpxBankRedirect;
use App\Services\Payment\PaymentSurface;
use App\Support\StorefrontRegion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

/**
 * ADR-068 decision 5 — the self-serve subscribe payload. The plan is
 * the only monetary input trusted from the client (ORD-9 — the fee is
 * read from `membership_plans` server-side); everything else is either
 * an identifier or a passthrough. The session token (brand + email) is
 * resolved in the controller, not here.
 */
class SubscribeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        // ADR-151 decision 12: a bad tracking value is dropped, never a 422.
        $this->merge(['tracking' => TrackingContextRules::sanitize($this->input('tracking'))]);

        // Match CreateCheckoutRequest — an absent client key still yields
        // a stable per-request one so the attempt row's unique index holds.
        if (! $this->filled('idempotency_key')) {
            $this->merge(['idempotency_key' => (string) Str::uuid()]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // ADR-151 decision 12: optional attribution context (owned brands use it).
            ...TrackingContextRules::rules(),
            'membership_plan_id' => ['required', 'integer', 'exists:membership_plans,id'],
            'payment_method' => [
                'required',
                'string',
                new ChargeablePaymentChannel(PaymentSurface::Membership, app(StorefrontRegion::class)->currency()),
            ],
            'idempotency_key' => ['required', 'string', 'max:64'],
            // ADR-130: the bank picked on our page (this request names the channel `payment_method`).
            'fpx_bank_code' => FpxBankRedirect::rules('payment_method'),
            'channel_properties' => ['sometimes', 'array'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['payment_method' => 'payment method'];
    }
}
