<?php

namespace App\Services\Accounting;

use App\Models\Order;
use App\Models\Supplier;
use App\Models\SupplierBalanceReading;
use App\Models\SupplierBalanceSnapshot;
use App\Models\SupplierLedgerEntry;
use App\Services\Order\DeliveryStatus;
use App\Services\Supplier\SupplierBalanceReader;
use App\Support\MalaysiaTime;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * ADR-083 2026-11-25 addendum, decision 9: what each API supplier says it
 * holds at the instant a month ends, beside what our ledger says, so the
 * month-end pack compares them in the supplier's own currency (both exact).
 * A close runs days later, when the balance has already moved on, so this
 * runs on its own at 00:00 KL on the 1st (TaskSchedule).
 *
 * The balance call is a reading through `SupplierBalanceReader` (ADR-083
 * 2026-12-04 addendum, decision 6), the same one `app:refresh-supplier-balances`
 * takes. When it fails, the balance the supplier reported on the month's last delivered
 * order stands in, compared with our ledger at the month end; the same
 * reading rebuilds months taken before this existed.
 */
final class SupplierBalanceSnapshotService
{
    /** A reading this soon after the month starts is the month-end one (the scheduled reading also runs at 00:00). */
    private const SHARED_READING_MINUTES = 5;

    public function __construct(private readonly SupplierBalanceReader $reader) {}

    /**
     * Snapshots the month that has just ended (KL). Only on the 1st: any
     * other day is a different instant from the month end, so nothing is
     * taken. A month already snapshotted is left as it is, so a rerun on the
     * 1st after a failure fills only what is missing.
     *
     * @return int how many suppliers were snapshotted
     */
    public function takeMonthEnd(): int
    {
        $kl = now(MalaysiaTime::TIMEZONE);
        if ($kl->day !== 1) {
            return 0;
        }
        $period = $kl->copy()->subMonthNoOverflow()->startOfMonth()->toDateString();
        $taken = 0;

        foreach (Supplier::balanceReadable() as $supplier) {
            if (SupplierBalanceSnapshot::query()->where('supplier_id', $supplier->id)->whereDate('period_month', $period)->exists()) {
                continue;
            }

            SupplierBalanceSnapshot::query()->create(['supplier_id' => $supplier->id, 'period_month' => $period, ...$this->reading($supplier, $kl->copy()->startOfDay()->utc(), $period)]);
            $taken++;
        }

        return $taken;
    }

    /**
     * The balance the supplier reported on its last delivered order before
     * `$before`, beside our ledger as at `$before` (the month end). Checked
     * on prod for September and October 2026: both agree to the rupiah.
     * Our ledger "right after that order" would not: a top-up is recorded
     * after its money is already being spent, so mid-month the two orderings
     * disagree even when nothing is wrong.
     *
     * @return ?array{reported: string, ledger: string, order_number: string}
     */
    public function lastOrderBalance(Supplier $supplier, CarbonInterface $before): ?array
    {
        $order = Order::query()->real()
            ->where('supplier_id', $supplier->id)
            ->where('delivery_status', DeliveryStatus::Delivered->value)
            ->where('delivered_at', '<', $before)
            ->whereNotNull('supplier_response->buyer_last_saldo')
            ->orderByDesc('delivered_at')->orderByDesc('id')
            ->first();

        if ($order === null) {
            return null;
        }

        return [
            'reported' => self::decimal($order->supplier_response['buyer_last_saldo']),
            'ledger' => self::decimal(SupplierLedgerEntry::query()->where('supplier_id', $supplier->id)->where('created_at', '<', $before)->sum('amount')),
            'order_number' => $order->order_number,
        ];
    }

    /**
     * ADR-083 2026-12-04 addendum, decision 6: the month end is a balance
     * reading like any other. One taken in the first minutes of the month
     * (the scheduled reading also runs at 00:00) is copied rather than a
     * second call made.
     *
     * @return array{taken_at: Carbon, source: string, reported_balance: ?string, ledger_balance: string, in_flight: list<string>, note: ?string}
     */
    private function reading(Supplier $supplier, Carbon $monthStart, string $period): array
    {
        $reading = SupplierBalanceReading::query()->where('supplier_id', $supplier->id)
            ->whereBetween('taken_at', [$monthStart, $monthStart->copy()->addMinutes(self::SHARED_READING_MINUTES)])
            ->oldest('id')->first();

        $error = null;
        try {
            $reading ??= $this->reader->read($supplier, SupplierBalanceReading::SOURCE_MONTH_END);
        } catch (Throwable $e) {
            report($e);
            $error = $e->getMessage();
        }

        if ($reading !== null && $reading->outcome !== SupplierBalanceReading::OUTCOME_FAILED) {
            return ['taken_at' => $reading->taken_at, 'source' => SupplierBalanceSnapshot::SOURCE_API, 'reported_balance' => self::decimal($reading->reported_balance),
                'ledger_balance' => self::decimal($reading->ledger_balance), 'in_flight' => $reading->in_flight,
                'note' => $reading->outcome === SupplierBalanceReading::OUTCOME_MOVED ? 'Our ledger or the orders in flight changed while the balance call was out; the two figures may be a moment apart.' : null];
        }

        $failure = $reading?->note ?? $error ?? 'The supplier returned no balance.';
        $takenAt = $reading?->taken_at ?? now();
        $ledger = self::decimal(SupplierLedgerEntry::query()->where('supplier_id', $supplier->id)->where('created_at', '<=', $takenAt)->sum('amount'));
        $inFlight = $reading?->in_flight ?? [];
        $fallback = $this->lastOrderBalance($supplier, Carbon::parse($period, MalaysiaTime::TIMEZONE)->addMonthNoOverflow());

        return $fallback === null
            ? ['taken_at' => $takenAt, 'source' => SupplierBalanceSnapshot::SOURCE_API, 'reported_balance' => null, 'ledger_balance' => $ledger, 'in_flight' => $inFlight, 'note' => "No balance: {$failure}"]
            : ['taken_at' => $takenAt, 'source' => SupplierBalanceSnapshot::SOURCE_LAST_ORDER, 'reported_balance' => $fallback['reported'], 'ledger_balance' => $fallback['ledger'], 'in_flight' => $inFlight,
                'note' => "Balance call failed ({$failure}); using the balance the supplier reported on {$fallback['order_number']}, the month's last delivered order, against our ledger at the month end."];
    }

    /** A supplier-currency amount as the decimal(20,4) string it is stored as. */
    private static function decimal(mixed $amount): string
    {
        return number_format((float) $amount, 4, '.', '');
    }
}
