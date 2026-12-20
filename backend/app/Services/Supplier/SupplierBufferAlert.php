<?php

namespace App\Services\Supplier;

use App\Models\Supplier;
use App\Services\Backup\BackupFailureAlerter;
use Illuminate\Support\Facades\Log;

/**
 * ADR-115 2026-12-20 addendum: one email when a supplier falls below its
 * buffer and one more if it falls below the urgent level, per shortage, not
 * per day. The shortage ends only when the balance is back at the required
 * figure plus REARM_PCT (a top-up), so a small refund near the line cannot
 * start a second one. Each claim is a conditional update, so two checks
 * racing on the same drop send one email.
 */
final class SupplierBufferAlert
{
    public const REARM_PCT = 10;

    public function __construct(
        private readonly SupplierBufferService $buffers,
        private readonly BackupFailureAlerter $alerter,
    ) {}

    public function check(Supplier $supplier): void
    {
        $buffer = $this->buffers->assess($supplier);

        if ($buffer === null || $buffer->balance * 100 >= $buffer->required * (100 + self::REARM_PCT)) {
            if ($supplier->low_balance_alerted_at !== null || $supplier->low_balance_urgent_alerted_at !== null) {
                Supplier::query()->whereKey($supplier->id)->update(['low_balance_alerted_at' => null, 'low_balance_urgent_alerted_at' => null]);
            }

            return;
        }

        if ($buffer->isUrgent()) {
            // The urgent email covers the plain one: a drop straight past both sends only this.
            $this->claim($supplier, 'low_balance_alerted_at');
            if ($this->claim($supplier, 'low_balance_urgent_alerted_at')) {
                $this->send($supplier, $buffer, urgent: true);
            }

            return;
        }

        if ($buffer->isShort() && $this->claim($supplier, 'low_balance_alerted_at')) {
            $this->send($supplier, $buffer, urgent: false);
        }
    }

    private function claim(Supplier $supplier, string $column): bool
    {
        return Supplier::query()->whereKey($supplier->id)->whereNull($column)->update([$column => now()]) === 1;
    }

    private function send(Supplier $supplier, SupplierBuffer $buffer, bool $urgent): void
    {
        Log::warning($urgent ? 'Supplier balance is below its urgent level' : 'Supplier balance is below its buffer', ['supplier' => $supplier->slug, ...$buffer->toArray()]);

        $context = $urgent ? "URGENT: {$supplier->name} balance may run out soon" : "{$supplier->name} balance is too low";
        $this->alerter->alert($context, $this->message($supplier, $buffer, $urgent), 'Supplier balance');
    }

    private function message(Supplier $supplier, SupplierBuffer $buffer, bool $urgent): string
    {
        $c = $supplier->currency;
        $amount = fn (float $v, ?float $myr) => "{$c} ".number_format($v, $c === 'IDR' ? 0 : 2).($myr === null || $c === 'MYR' ? '' : ' (about RM '.number_format($myr, 2).')');
        $why = $buffer->floor !== null && $buffer->required <= $buffer->floor
            ? 'your low-balance floor'
            : "the busiest {$buffer->coverHours} hours of the last 60 days";
        $holds = "{$supplier->name} holds {$amount($buffer->balance, $buffer->balanceMyr)}.";

        if ($urgent) {
            return "{$holds} The busiest {$buffer->urgentHours} hours of the last 60 days spent {$amount($buffer->urgent, $buffer->urgentMyr)}, "
                .'so a busy stretch could empty it. Orders fail at this supplier once it is empty. Top up now. Details: Admin → Balance.';
        }

        return "{$holds} To cover {$why} it needs {$amount($buffer->required, $buffer->requiredMyr)}. "
            .'Top up now. This email comes once until a top-up brings the balance '.self::REARM_PCT.'% above that figure; one more follows only if it falls to the urgent level. Details: Admin → Balance.';
    }
}
