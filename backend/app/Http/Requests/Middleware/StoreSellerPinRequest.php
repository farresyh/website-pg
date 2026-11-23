<?php

namespace App\Http\Requests\Middleware;

use Illuminate\Foundation\Http\FormRequest;

/** ADR-146 decision 15: a SKU the optimizer never touches, with why. */
class StoreSellerPinRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'sku' => ['required', 'string', 'max:64', 'unique:digiflazz_seller_pins,sku'],
            'note' => ['required', 'string', 'max:255'],
        ];
    }
}
