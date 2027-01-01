<?php

namespace App\Http\Requests\Middleware;

use App\Services\Supplier\Digiflazz\Seller\PanelGroups;
use App\Services\Supplier\Digiflazz\Seller\SellerOptimizer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** ADR-146 2027-01-01 addendum (run scope): Run now for every SKU (no scope), one category or one game. */
class StoreSellerRunRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $supplier = SellerOptimizer::supplier();

        return [
            'scope' => ['nullable', 'string', Rule::in($supplier === null ? [] : array_column(PanelGroups::options($supplier), 'value'))],
        ];
    }
}
