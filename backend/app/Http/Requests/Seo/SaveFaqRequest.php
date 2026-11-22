<?php

namespace App\Http\Requests\Seo;

use App\Rules\SharedBrandText;
use Illuminate\Foundation\Http\FormRequest;

/**
 * ADR-120 decision 13: one FAQ entry. Plain text — rendered escaped, never as HTML.
 * Every brand shows it, so it never names the primary (`SharedBrandText`).
 */
class SaveFaqRequest extends FormRequest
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
            'question' => ['required', 'string', 'max:255', new SharedBrandText],
            'answer' => ['required', 'string', 'max:2000', new SharedBrandText],
            'sort_order' => ['required', 'integer', 'min:0', 'max:65535'],
            'is_active' => ['required', 'boolean'],
        ];
    }
}
