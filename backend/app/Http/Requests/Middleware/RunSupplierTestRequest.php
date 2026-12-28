<?php

namespace App\Http\Requests\Middleware;

use App\Services\Supplier\Digiflazz\DigiflazzTestCase;
use App\Services\Supplier\Digiflazz\DigiflazzTestOrders;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RunSupplierTestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'call' => ['required', 'in:balance,products,test_order'],
            'search' => ['nullable', 'string', 'max:100'],
            'case' => ['required_if:call,test_order', 'nullable', Rule::enum(DigiflazzTestCase::class)],
            'reference' => ['nullable', 'string', 'regex:'.DigiflazzTestOrders::REFERENCE_PATTERN],
        ];
    }
}
