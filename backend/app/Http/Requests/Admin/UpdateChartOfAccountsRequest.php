<?php

namespace App\Http\Requests\Admin;

use App\Services\Accounting\ChartOfAccounts;
use Illuminate\Foundation\Http\FormRequest;

/**
 * ADR-083 2026-12-09 addendum, decisions 8 and 25: codes and names for some
 * accounts, and the financial year end's month. Uniqueness across every
 * account is checked by `ChartOfAccounts::save()`.
 */
class UpdateChartOfAccountsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'accounts' => ['present', 'array'],
            'accounts.*.key' => ['required', 'string', 'max:64', 'distinct'],
            'accounts.*.code' => ['required', 'string', 'max:'.ChartOfAccounts::CODE_MAX],
            'accounts.*.name' => ['required', 'string', 'max:100'],
            'financial_year_end_month' => ['required', 'integer', 'min:1', 'max:12'],
        ];
    }
}
