<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * ADR-083 2026-10-10 addendum, decisions 9–14 — structure only. Whether the
 * month may close, the allocation total, every cash account being present,
 * its statement's sum and the gap note are `MonthCloseService::close()`'s rules.
 */
class CloseAccountingMonthRequest extends FormRequest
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
            'year' => ['required', 'integer', 'min:2020', 'max:2100'],
            'month' => ['required', 'integer', Rule::in(range(1, 12))],
            'lines' => ['present', 'array', 'max:20'],
            'lines.*.budget_envelope_id' => ['required', 'integer', 'exists:budget_envelopes,id'],
            'lines.*.amount_sen' => ['required', 'integer', 'between:-1000000000,1000000000', 'not_in:0'],
            'cash_balances' => ['present', 'array', 'max:20'],
            'cash_balances.*.cash_account_id' => ['required', 'integer', 'exists:cash_accounts,id'],
            // ADR-083 2026-12-29 second addendum, decision 2: the bank statement's four figures.
            'cash_balances.*.opening_sen' => ['required', 'integer', 'between:-1000000000,1000000000'],
            'cash_balances.*.in_sen' => ['required', 'integer', 'between:0,1000000000'],
            'cash_balances.*.out_sen' => ['required', 'integer', 'between:0,1000000000'],
            'cash_balances.*.balance_sen' => ['required', 'integer', 'between:-1000000000,1000000000'],
            'gap_note' => ['nullable', 'string', 'max:2000'],
            // ADR-083 2026-12-29 addendum, decision 16: the figures the admin was shown, compared at the close and never used as figures.
            'figures_key' => ['required', 'string', 'size:40'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'figures_key.*' => 'Reload the page and check the figures again before closing.',
            'cash_balances.*.*.required' => "Reload the page and enter each bank statement's four figures: opening, money in, money out and closing.",
        ];
    }
}
