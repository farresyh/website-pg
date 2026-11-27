<?php

namespace App\Http\Requests\NightMarket;

use Illuminate\Foundation\Http\FormRequest;

/** ADR-141 decision 8: a customer with no history picks the game their first cards come from. */
class DealNightMarketCardsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'game_id' => ['required', 'integer', 'exists:games,id'],
        ];
    }
}
