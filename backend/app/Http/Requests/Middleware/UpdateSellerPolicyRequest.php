<?php

namespace App\Http\Requests\Middleware;

use App\Services\Supplier\Digiflazz\Seller\SellerChoice;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** ADR-146 decision 2: a game's policy and, for Trusted list, its sellers. */
class UpdateSellerPolicyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'policy' => ['required', Rule::in([SellerChoice::AUTO, SellerChoice::TRUSTED, SellerChoice::MANUAL])],
            'trusted_sellers' => ['array', 'max:50'],
            'trusted_sellers.*' => ['string', 'max:255', 'distinct'],
        ];
    }
}
