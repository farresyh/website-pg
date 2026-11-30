<?php

namespace App\Http\Requests\CsKnowledge;

use App\Models\CsKnowledgeEntry;
use App\Services\CsAssistant\CsTextCheck;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** ADR-136 decision 17: an approved knowledge entry (create, edit, approve a suggestion). */
class CsKnowledgeEntryRequest extends FormRequest
{
    public const MAX_QUESTIONS = 20;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'category' => ['required', Rule::in(CsKnowledgeEntry::CATEGORIES)],
            'questions' => ['required', 'array', 'min:1', 'max:'.self::MAX_QUESTIONS],
            'questions.*' => ['required', 'string', 'max:500'],
            'answer' => ['required', 'string', 'max:2000'],
            'affiliate_id' => ['nullable', 'integer', Rule::exists('affiliates', 'id')->whereNull('deleted_at')],
            'game_id' => ['nullable', 'integer', 'exists:games,id'],
            'valid_until' => ['nullable', 'date', 'after_or_equal:today'],
        ];
    }

    /** 2026-11-30 addendum (1): the same check the prompt applies, so the admin sees it on save. */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $problems = app(CsTextCheck::class)->entry((string) $this->input('answer'), array_values((array) $this->input('questions')), $this->integer('affiliate_id') ?: null);
            if ($problems !== []) {
                $validator->errors()->add('answer', 'The assistant could not use this entry: '.implode(', ', $problems).'.');
            }
        }];
    }
}
