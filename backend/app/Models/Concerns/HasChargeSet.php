<?php

namespace App\Models\Concerns;

use App\Services\Payment\Charge;
use App\Services\Region\Region;

/**
 * ADR-154 2026-12-15 PR 5 addendum, point 11: a record that keeps the
 * customer's charge in `currency` / `charge_amount_minor` beside its MYR
 * book. Null charge means a Malaysian record, charged its MYR book.
 */
trait HasChargeSet
{
    /** The MYR book of what was charged. */
    abstract protected function chargedSen(): int;

    /** What a gateway must say it was paid. Every amount check compares against this. */
    public function expectedCharge(): Charge
    {
        return $this->charge_amount_minor === null
            ? Charge::myr($this->chargedSen())
            : new Charge($this->currency, (int) $this->charge_amount_minor);
    }

    /** The region it was bought in (null `region` is a Malaysian record). */
    public function regionEnum(): Region
    {
        return Region::from($this->region ?? Region::MY->value);
    }

    /**
     * Nothing left to pay a gateway, judged in the currency charged (ADR-154
     * 2026-12-17 pre-launch addendum, point 4): a few centavos book as MYR 0,
     * so the MYR book alone cannot say it. Checkout, the payment request, the
     * funding source and the receipt all ask this.
     */
    public function isCoveredByVoucher(): bool
    {
        return $this->expectedCharge()->minor === 0;
    }

    public function isForeign(): bool
    {
        return $this->charge_amount_minor !== null;
    }
}
