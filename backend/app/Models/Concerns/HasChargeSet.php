<?php

namespace App\Models\Concerns;

use App\Services\Payment\Charge;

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

    public function isForeign(): bool
    {
        return $this->charge_amount_minor !== null;
    }
}
