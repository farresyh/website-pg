<?php

namespace App\Services\Accounting;

use App\Models\Order;
use App\Models\Supplier;
use App\Models\SupplierBalanceSnapshot;
use App\Models\SupplierLedgerEntry;
use App\Services\Order\DeliveryStatus;
use App\Services\Supplier\SupplierAdapterFactory;
use App\Services\Supplier\SupplierConfigSchema;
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
 * The balance call is read-only, like `app:refresh-supplier-balances`. When
 * it fails, the balance the supplier reported on the month's last delivered
 * order stands in, compared with our ledger right after that order's
 * drawdown; the same reading rebuilds months taken before this existed.
 */
final class SupplierBalanceSnapshotService
{
    public function __construct(private readonly SupplierAdapterFactory $adapters) {}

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
        $now = now();
        $kl = $now->copy()->setTimezone(MalaysiaTime::TIMEZONE);
        if ($kl->day !== 1) {
            return 0;
        }
        $period = $kl->copy()->subMonthNoOverflow()->startOfMonth()->toDateString();
        $taken = 0;

        $suppliers = Supplier::query()->where('is_active', true)->apiBacked()->get()
            ->filter(fn (Supplier $s) => SupplierConfigSchema::missingKeys($s->driver, $s->api_config ?? []) === []);

        foreach ($suppliers as $supplier) {
            if (SupplierBalanceSnapshot::query()->where('supplier_id', $supplier->id)->whereDate('period_month', $period)->exists()) {
                continue;
            }

            SupplierBalanceSnapshot::query()->create(['supplier_id' => $supplier->id, 'period_month' => $period, 'taken_at' => $now, ...$this->reading($supplier, $now, $period)]);
            $taken++;
        }

        return $taken;
    }

    /**
     * The balance the supplier reported on its last delivered order before
     * `$before`, and our ledger right after that order's drawdown.
     *
     * @return ?array{reported: string, ledger: string, order_number: string}
     */
    public function lastOrderBalance(Supplier $supplier, CarbonInterface $before): ?array
    {
        $order = Order::query()
            ->where('supplier_id', $supplier->id)
            ->where('delivery_status', DeliveryStatus::Delivered->value)
            ->where('delivered_at', '<', $before)
            ->whereNotNull('supplier_response->buyer_last_saldo')
            ->orderByDesc('delivered_at')->orderByDesc('id')
            ->first();
        $drawdown = $order === null ? null : SupplierLedgerEntry::query()
            ->where('supplier_id', $supplier->id)
            ->where('type', SupplierLedgerEntryType::OrderDrawdown->value)
            ->where('reference_type', 'order')->where('reference_id', $order->id)
            ->latest('id')->first();

        if ($drawdown === null) {
            return null;
        }

        return [
            'reported' => self::decimal($order->supplier_response['buyer_last_saldo']),
            'ledger' => self::decimal(SupplierLedgerEntry::query()->where('supplier_id', $supplier->id)->where('id', '<=', $drawdown->id)->sum('amount')),
            'order_number' => $order->order_number,
        ];
    }

    /** @return array{source: string, reported_balance: ?string, ledger_balance: string, in_flight: list<string>, note: ?string} */
    private function reading(Supplier $supplier, Carbon $now, string $period): array
    {
        $ledger = self::decimal(SupplierLedgerEntry::query()->where('supplier_id', $supplier->id)->where('created_at', '<=', $now)->sum('amount'));
        $inFlight = Order::query()->where('supplier_id', $supplier->id)
            ->whereIn('delivery_status', [DeliveryStatus::Pending->value, DeliveryStatus::Processing->value])
            ->orderBy('id')->pluck('order_number')->all();

        try {
            $response = $this->adapters->for($supplier)->checkBalance();
            $failure = $response->success && is_numeric($response->data['balance'] ?? null) ? null : ($response->errorMessage ?? 'The supplier returned no balance.');
        } catch (Throwable $e) {
            report($e);
            $failure = $e->getMessage();
        }

        if ($failure === null) {
            return ['source' => SupplierBalanceSnapshot::SOURCE_API, 'reported_balance' => self::decimal($response->data['balance']), 'ledger_balance' => $ledger, 'in_flight' => $inFlight, 'note' => null];
        }

        $monthEnd = Carbon::parse($period, MalaysiaTime::TIMEZONE)->addMonthNoOverflow();
        $fallback = $this->lastOrderBalance($supplier, $monthEnd);

        return $fallback === null
            ? ['source' => SupplierBalanceSnapshot::SOURCE_API, 'reported_balance' => null, 'ledger_balance' => $ledger, 'in_flight' => $inFlight, 'note' => "No balance: {$failure}"]
            : ['source' => SupplierBalanceSnapshot::SOURCE_LAST_ORDER, 'reported_balance' => $fallback['reported'], 'ledger_balance' => $fallback['ledger'], 'in_flight' => $inFlight,
                'note' => "Balance call failed ({$failure}); using the balance the supplier reported on {$fallback['order_number']}, the month's last delivered order, against our ledger right after it."];
    }

    /** A supplier-currency amount as the decimal(20,4) string it is stored as. */
    private static function decimal(mixed $amount): string
    {
        return number_format((float) $amount, 4, '.', '');
    }
}
