<?php

namespace App\Http\Requests\ResellerPortal;

/** ADR-159 decisions 11 to 13: the browser says what price it showed, never what to charge. */
class PlaceOrderRequest extends OrderQuoteRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return parent::rules() + [
            'max_price_sen' => ['required', 'integer', 'min:1'],
            'idempotency_key' => ['required', 'uuid'],
            'accept_repeat' => ['sometimes', 'boolean'],
        ];
    }
}
