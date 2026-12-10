<?php

namespace App\Http\Requests\Middleware;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * ADR-146 2026-12-10 addendum: one poll from the Chrome extension, with the
 * state of its panel tab and, during a run, the answer to the last call.
 * The device's bearer token is checked in the controller.
 */
class PollSellerRelayRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'state' => ['required', Rule::in(['ready', 'login', 'challenge'])],
            'version' => ['required', 'string', 'max:20'],
            'answer' => ['nullable', 'array'],
            'answer.id' => ['required_with:answer', 'uuid'],
            'answer.status' => ['required_with:answer', 'integer', 'between:0,599'],
            'answer.headers' => ['nullable', 'array'],
            'answer.headers.*' => ['string', 'max:2000'],
            'answer.body' => ['nullable', 'string', 'max:5000000'],
        ];
    }
}
