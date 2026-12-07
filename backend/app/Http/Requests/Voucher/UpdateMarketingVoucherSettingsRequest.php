<?php

namespace App\Http\Requests\Voucher;

use App\Models\BudgetEnvelope;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * ADR-153 decisions 3 and 4: the envelope new marketing vouchers are charged
 * to (an active one; a change never moves an existing voucher's charge) and
 * the create form's default expiry.
 */
class UpdateMarketingVoucherSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'marketing_voucher_envelope_id' => ['sometimes', 'required', 'integer', Rule::exists(BudgetEnvelope::class, 'id')->where('is_active', true)],
            'marketing_voucher_expiry_months' => ['sometimes', 'integer', 'min:1', 'max:24'],
        ];
    }
}
