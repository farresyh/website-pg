<?php

namespace App\Http\Requests\Middleware;

use App\Services\Supplier\Digiflazz\Seller\SellerOptimizer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** ADR-146 decisions 10, 22: mode and rise cap. */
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
            'mode' => ['required', Rule::in([SellerOptimizer::MODE_OFF, SellerOptimizer::MODE_DRY_RUN, SellerOptimizer::MODE_LIVE])],
            'rise_cap_pct' => ['required', 'numeric', 'min:0', 'max:100'],
        ];
    }
}
