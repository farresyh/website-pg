<?php

namespace App\Http\Requests\ResellerPortal;

use Illuminate\Foundation\Http\FormRequest;

/** ADR-159 decision 10. The game's own ID rules are checked once the product is known (`PortalOrdering`). */
class OrderQuoteRequest extends FormRequest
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
            'product_code' => ['required', 'string', 'max:32'],
            'player_id' => ['required', 'string', 'max:64'],
            'server_id' => ['nullable', 'string', 'max:64'],
        ];
    }
}
