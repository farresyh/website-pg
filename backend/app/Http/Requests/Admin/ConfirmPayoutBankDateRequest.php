<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/** ADR-022 2026-12-10 addendum, decision 3: the date the payout is on the bank statement. */
class ConfirmPayoutBankDateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'bank_date' => ['required', 'date_format:Y-m-d'],
        ];
    }
}
