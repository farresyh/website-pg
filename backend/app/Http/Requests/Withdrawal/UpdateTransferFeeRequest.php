<?php

namespace App\Http\Requests\Withdrawal;

use Illuminate\Foundation\Http\FormRequest;

/** ADR-148 decision 39: the TT fee on a Pending clipper ticket; the business rules are in WithdrawalPayoutService. */
class UpdateTransferFeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['transfer_fee_sen' => ['required', 'integer', 'min:0', 'max:100000']];
    }
}
