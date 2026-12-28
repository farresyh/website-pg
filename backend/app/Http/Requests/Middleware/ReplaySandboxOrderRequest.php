<?php

namespace App\Http\Requests\Middleware;

use App\Services\Sandbox\SandboxScenario;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReplaySandboxOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'scenario' => ['required', Rule::enum(SandboxScenario::class)],
            // Left out = the package the order already has.
            'package_id' => ['nullable', 'integer', 'exists:packages,id'],
            // ADR-105 decision 11: the same loss gate as a real resend.
            'override_reason' => ['nullable', 'string', 'max:255'],
        ];
    }
}
