<?php

namespace App\Http\Requests\Admin;

use App\Services\Accounting\AccountingEvidenceService;
use App\Services\Accounting\EvidenceSubject;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * ADR-083 2026-11-25 addendum, decision 6. Structural only: whether the
 * record moved real money is checked by AccountingEvidenceService::add().
 */
class StoreAccountingEvidenceRequest extends FormRequest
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
            'subject_type' => ['required', Rule::enum(EvidenceSubject::class)],
            'subject_id' => ['required', 'integer', 'min:1'],
            'file' => ['nullable', 'required_without:note', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
            'note' => ['nullable', 'required_without:file', 'string', 'min:'.AccountingEvidenceService::MIN_NOTE_LENGTH, 'max:1000'],
        ];
    }
}
