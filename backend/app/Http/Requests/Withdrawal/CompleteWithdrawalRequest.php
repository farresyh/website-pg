<?php

namespace App\Http\Requests\Withdrawal;

use Illuminate\Foundation\Http\FormRequest;

/**
 * ADR-083 2026-11-25 addendum, decision 7. Structural only: the amount is
 * the approved ticket's, and the transfer-date rule lives in
 * WithdrawalController::complete() (AccountingPeriod::assertTransferDate).
 */
class CompleteWithdrawalRequest extends FormRequest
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
            'transferred_on' => ['required', 'date_format:Y-m-d'],
            'bank_reference' => ['required', 'string', 'min:3', 'max:100'],
            'proof' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
            // ADR-148 S16: the TT fee the bank actually charged on a clipper's foreign payout.
            'transfer_fee_sen' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'],
        ];
    }
}
