<?php

namespace App\Http\Requests\Middleware;

use App\Services\Supplier\Digiflazz\Seller\SellerOptimizer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** ADR-146 decisions 8, 10, 22: mode, rise cap, and a newly pasted panel cookie (blank keeps the stored one). */
class UpdateSellerOptimizerSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // Phase 1 has no Live.
            'mode' => ['required', Rule::in([SellerOptimizer::MODE_OFF, SellerOptimizer::MODE_DRY_RUN])],
            'rise_cap_pct' => ['required', 'numeric', 'min:0', 'max:100'],
            'cookie' => ['nullable', 'string', 'max:8000'],
        ];
    }
}
