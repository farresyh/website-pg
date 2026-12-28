<?php

namespace App\Http\Requests\Middleware;

use App\Services\Sandbox\SandboxScenario;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Whether the scenario fits the package and the payer is SandboxOrderService's to say. */
class CreateSandboxOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'package_id' => ['required', 'integer', 'exists:packages,id'],
            'scenario' => ['required', Rule::enum(SandboxScenario::class)],
            // Left out = a storefront order.
            'reseller_id' => ['nullable', 'integer', Rule::exists('resellers', 'id')->whereNull('deleted_at')],
            'player_id' => ['nullable', 'string', 'max:255'],
            'server_id' => ['nullable', 'string', 'max:255'],
        ];
    }
}
