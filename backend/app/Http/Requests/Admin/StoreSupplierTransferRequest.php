<?php

namespace App\Http\Requests\Admin;

use App\Services\Accounting\PaidFrom;
use App\Services\Accounting\PaymentRecordGuard;
use App\Support\MalaysiaTime;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * ADR-083 decision 2: recording a capital transfer of company funds into
 * a supplier's prepaid account. `amount_myr_sent`/`fee_myr` are
 * admin-typed by design — this is a bookkeeping record of a real transfer
 * that already happened, not a client-trusted checkout value.
 *
 * ADR-083 2026-09-15 addendum: `supplier_fee` — the supplier's own
 * deposit-side cut (e.g. Digiflazz's flat IDR fee), distinct from
 * `fee_myr` (Wise/Airwallex's fee). Optional — not every channel/
 * supplier has one.
 */
class StoreSupplierTransferRequest extends FormRequest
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
            'transferred_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now(MalaysiaTime::TIMEZONE)->toDateString()],
            'source_channel' => ['required', 'string', 'in:wise,airwallex,bank'],
            'paid_by' => ['nullable', 'string', Rule::in(array_map(fn (PaidFrom $p) => $p->value, PaidFrom::cases()))],
            'amount_myr_sent' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'fee_myr' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'currency' => ['required', 'string', 'size:3', 'uppercase'],
            'amount_foreign_received' => ['required', 'numeric', 'min:0.0001'],
            'supplier_fee' => ['nullable', 'numeric', 'min:0'],
            'reference_no' => ['nullable', 'string', 'max:191'],
            // ADR-134 decision 16: set after the admin confirms a rate outside the supplier's spread band.
            'confirm_spread' => ['sometimes', 'boolean'],
            // ADR-083 2026-12-29 addendum, decisions 5 and 6: the form's own key, and why a record like an earlier one is real.
            'idempotency_key' => ['nullable', 'uuid'],
            'duplicate_reason' => ['nullable', 'string', 'min:'.PaymentRecordGuard::MIN_REASON_LENGTH, 'max:500'],
            'receipt' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $gross = (float) $this->input('amount_foreign_received', 0);
            $fee = (float) $this->input('supplier_fee', 0);

            if ($fee > $gross) {
                $validator->errors()->add(
                    'supplier_fee',
                    'Supplier fee cannot exceed the gross amount received — the net credit would go negative.',
                );
            }
        });
    }
}
