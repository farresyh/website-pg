<?php

namespace App\Http\Requests\Onboarding;

use App\Rules\ChargeablePaymentChannel;
use App\Services\Payment\Chip\FpxBankRedirect;
use App\Services\Payment\PaymentSurface;
use App\Services\Region\Region;
use Illuminate\Foundation\Http\FormRequest;

/**
 * ADR-133 2026-12-23 addendum, decisions 4–5: the self-serve Pay. No amount: the first top-up is
 * the chosen tier's fixed amount, computed on the server. The consent covers the stage-2 notice and
 * the reseller terms.
 */
class PayStageTwoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'consent' => ['accepted'],
            'reseller_tier_id' => ['required', 'integer'],
            'channel_code' => ['required', 'string', new ChargeablePaymentChannel(PaymentSurface::ResellerTopup, Region::MY->currency())],
            'fpx_bank_code' => FpxBankRedirect::rules(),
            'channel_properties' => ['sometimes', 'array'],
        ];
    }
}
