<?php

namespace App\Http\Requests\Blacklist;

use App\Rules\PossiblePhone;
use App\Services\Fraud\BlacklistEntryType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * FRAUD-3: reason is required - never an optional field, matching
 * this codebase's existing discipline for blacklist/adjustment-style
 * actions (see ledger_entries.reason for `adjustment` rows).
 */
class CreateBlacklistEntryRequest extends FormRequest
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
            'type' => ['required', Rule::in(array_column(BlacklistEntryType::cases(), 'value'))],
            // ADR-116 2026-12-13 addendum: a phone entry is a Malaysian number, or another country's with its +code.
            'value' => ['required', 'string', 'max:255', Rule::when($this->input('type') === BlacklistEntryType::Phone->value, [new PossiblePhone(null)])],
            'reason' => ['required', 'string', 'max:1000'],
        ];
    }
}
