<?php

namespace App\Http\Requests\Settings;

use Illuminate\Foundation\Http\FormRequest;

/**
 * ADR-141 decisions 13 and 18: the Night Market kill switch and its money
 * settings, behind MFA step-up. The cut is permille of a package's markup
 * (min ≤ max; a combo's maximum is not below the minimum, or the clamp
 * would lift a combo above its own cap). The profit floor is basis points
 * of cost and never zero: the founder never sells at cost.
 */
class UpdateNightMarketPolicyRequest extends FormRequest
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
            'night_market_enabled' => ['required', 'boolean'],
            'night_market_min_cut_permille' => ['required', 'integer', 'min:0', 'max:1000'],
            'night_market_max_cut_permille' => ['required', 'integer', 'gte:night_market_min_cut_permille', 'max:1000'],
            'night_market_combo_max_cut_permille' => ['required', 'integer', 'gte:night_market_min_cut_permille', 'max:1000'],
            'night_market_min_profit_bps' => ['required', 'integer', 'min:1', 'max:10000'],
            'night_market_min_saving_sen' => ['required', 'integer', 'min:0', 'max:100000'],
            'night_market_alert_saving_sen' => ['required', 'integer', 'min:0', 'max:10000000'],
        ];
    }
}
