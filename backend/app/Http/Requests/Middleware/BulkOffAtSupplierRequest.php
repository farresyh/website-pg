<?php

namespace App\Http\Requests\Middleware;

use Illuminate\Foundation\Http\FormRequest;

/**
 * ADR-147 decision 20: bulk Dismiss on "Off at supplier". The frontend
 * sends the ids it lists; the controller re-checks each is still off for a
 * supplier reason, never assuming "all" server-side.
 */
class BulkOffAtSupplierRequest extends FormRequest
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
            'package_ids' => ['required', 'array', 'min:1'],
            'package_ids.*' => ['integer', 'exists:packages,id'],
        ];
    }
}
