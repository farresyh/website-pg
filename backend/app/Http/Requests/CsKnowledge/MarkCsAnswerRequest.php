<?php

namespace App\Http\Requests\CsKnowledge;

use Illuminate\Foundation\Http\FormRequest;

/** ADR-136 2026-12-26 addendum, PR 3: a super_admin marks an answer wrong, or takes the mark back. */
class MarkCsAnswerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['wrong' => ['required', 'boolean']];
    }
}
