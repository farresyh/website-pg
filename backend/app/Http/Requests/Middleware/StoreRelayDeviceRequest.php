<?php

namespace App\Http\Requests\Middleware;

use Illuminate\Foundation\Http\FormRequest;

/** ADR-146 2026-12-10 addendum, Q7: a computer whose Chrome relays the optimizer's panel calls. */
class StoreRelayDeviceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['name' => ['required', 'string', 'max:60']];
    }
}
