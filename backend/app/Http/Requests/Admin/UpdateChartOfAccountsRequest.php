<?php

namespace App\Http\Requests\Admin;

use App\Services\Accounting\ChartOfAccounts;
use App\Services\Accounting\FinancialYear;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * ADR-083 2026-12-09 addendum, decisions 8 and 25: codes and names for some
 * accounts, and the first financial year end: a month's last day, after the
 * books begin (September 2026) and at most 18 months from incorporation. Uniqueness across every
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
            'first_financial_year_end' => ['required', 'date_format:Y-m-d', Rule::in(FinancialYear::firstYearEndChoices())],
        ];
    }
}
