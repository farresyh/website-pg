<?php

namespace App\Services\Supplier;

use App\Models\Order;
use App\Models\OrderDeliveryLeg;
use App\Models\Supplier;
use App\Models\SupplierBalanceReading;
use App\Models\SupplierLedgerEntry;
use App\Services\Backup\BackupFailureAlerter;
use App\Services\Order\DeliveryStatus;
use App\Support\MalaysiaTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * ADR-083 2026-12-04 addendum: the one place a supplier's balance is asked
 * for and the only writer of the polled `Supplier.balance`. Every call is a
 * stored reading beside our ledger at the same moment, and drift is decided
 * here, never by comparing a live ledger with an older supplier figure.
 *
 * Callers: the scheduled reading, the Middleware Refresh and credential
 * probe, a recorded Supplier Funding change, and the month-end snapshot.
 */
final class SupplierBalanceReader
{
    public function __construct(
        private readonly SupplierAdapterFactory $adapters,
        private readonly BackupFailureAlerter $alerter,
    ) {}

    /**
     * Decision 2: our ledger (COUNT and SUM) and the in-flight set are read
     * before and after the call. The highest ledger id would not do: a
     * refund, transfer or adjustment is written inside a transaction, so a
     * lower id can commit after a higher one.
     *
     * @throws UnsupportedSupplierException|SupplierNotConfiguredException when the supplier has no working adapter
     */
    public function read(Supplier $supplier, string $source): SupplierBalanceReading
    {
        $adapter = $this->adapters->for($supplier);

        $before = $this->state($supplier);
        $response = $adapter->checkBalance();
        $after = $this->state($supplier);
        $takenAt = now();

        $balance = $response->success && is_numeric($response->data['balance'] ?? null) ? (float) $response->data['balance'] : null;
        $outcome = match (true) {
            $balance === null => SupplierBalanceReading::OUTCOME_FAILED,
            $before !== $after => SupplierBalanceReading::OUTCOME_MOVED,
            $after['in_flight'] !== [] => SupplierBalanceReading::OUTCOME_IN_FLIGHT,
            default => SupplierBalanceReading::OUTCOME_COMPARED,
        };
        $reported = $balance === null ? null : number_format($balance, 4, '.', '');

        $reading = SupplierBalanceReading::query()->create([
            'supplier_id' => $supplier->id,
            'taken_at' => $takenAt,
            'source' => $source,
            'outcome' => $outcome,
            'reported_balance' => $reported,
            'ledger_balance' => $after['sum'],
            'ledger_entries' => $after['count'],
            'in_flight' => $after['in_flight'],
            'is_drifted' => $this->isDrifted($supplier, $outcome, $reported, $after['sum']),
            'note' => $balance === null ? "[{$response->errorCode}] {$response->errorMessage}" : null,
        ]);

        // ADR-069 stress-test Q3: an open breaker is not evidence about the supplier, so it is not a test result.
        $stamp = $response->errorCode === 'CIRCUIT_OPEN' ? [] : [
            'last_tested_at' => $takenAt,
            'last_test_result' => $balance !== null ? 'success' : "failed: [{$response->errorCode}] {$response->errorMessage}",
        ];
        $supplier->recordPolledBalance($balance, $balance === null ? $stamp : [...$stamp, 'balance_checked_at' => $takenAt]);

        $this->alertDrift($supplier, $reading);

        return $reading;
    }

    /** @return array{count: int, sum: string, in_flight: list<string>} */
    private function state(Supplier $supplier): array
    {
        $ledger = SupplierLedgerEntry::query()->where('supplier_id', $supplier->id)
            ->selectRaw('COUNT(*) as entries, COALESCE(SUM(amount), 0) as total')->first();
        $inFlight = [DeliveryStatus::Pending->value, DeliveryStatus::Processing->value];

        $orders = Order::query()->real()->where('supplier_id', $supplier->id)->whereIn('delivery_status', $inFlight)
            ->orderBy('id')->pluck('order_number')->all();
        $legs = OrderDeliveryLeg::query()->ofRealOrder()->where('supplier_id', $supplier->id)->whereIn('status', $inFlight)
            ->with('order:id,order_number')->orderBy('id')->get()
            ->map(fn (OrderDeliveryLeg $leg) => "{$leg->order?->order_number} (leg {$leg->id})")->all();

        return [
            'count' => (int) $ledger->entries,
            'sum' => number_format((float) $ledger->total, 4, '.', ''),
            'in_flight' => [...$orders, ...$legs],
        ];
    }

    /**
     * Decision 5: drift only when this compared reading is over the threshold
     * and the previous compared reading shows the same difference. A single
     * one is the instant between a delivery's commit and its drawdown row, or
     * a recording a few minutes late; a lasting gap repeats exactly.
     */
    private function isDrifted(Supplier $supplier, string $outcome, ?string $reported, string $ledger): bool
    {
        $threshold = $supplier->api_config['drift_threshold'] ?? null;
        if ($outcome !== SupplierBalanceReading::OUTCOME_COMPARED || $reported === null || ! is_numeric($threshold)) {
            return false;
        }

        $difference = bcsub($reported, $ledger, 4);
        if (abs((float) $difference) <= (float) $threshold) {
            return false;
        }

        $previous = SupplierBalanceReading::query()->where('supplier_id', $supplier->id)
            ->where('outcome', SupplierBalanceReading::OUTCOME_COMPARED)->latest('id')->first();

        return $previous?->difference() === $difference;
    }

    /**
     * Decision 8: one email per supplier per Malaysia day while it drifts,
     * claimed with a conditional update (the SupplierBufferAlert pattern);
     * a compared reading without drift clears the claim.
     */
    private function alertDrift(Supplier $supplier, SupplierBalanceReading $reading): void
    {
        if (! $reading->is_drifted) {
            if ($reading->outcome === SupplierBalanceReading::OUTCOME_COMPARED && $supplier->drift_alerted_at !== null) {
                Supplier::query()->whereKey($supplier->id)->update(['drift_alerted_at' => null]);
            }

            return;
        }

        $todayStart = CarbonImmutable::now(MalaysiaTime::TIMEZONE)->startOfDay()->utc();
        $claimed = Supplier::query()->whereKey($supplier->id)
            ->where(fn ($q) => $q->whereNull('drift_alerted_at')->orWhere('drift_alerted_at', '<', $todayStart))
            ->update(['drift_alerted_at' => now()]) === 1;

        if (! $claimed) {
            return;
        }

        $needsReview = Order::query()->real()->where('supplier_id', $supplier->id)->where('delivery_status', DeliveryStatus::NeedsReview->value)->count()
            + OrderDeliveryLeg::query()->ofRealOrder()->where('supplier_id', $supplier->id)->where('status', DeliveryStatus::NeedsReview->value)->count();
        $fmt = fn (string $v) => number_format((float) $v, 2).' '.$supplier->currency;
        $at = $reading->taken_at->copy()->setTimezone(MalaysiaTime::TIMEZONE)->format('j M Y H:i');

        Log::warning('Supplier funding ledger differs from the supplier balance', ['supplier' => $supplier->slug, 'reading' => $reading->id, 'difference' => $reading->difference()]);
        $this->alerter->alert(
            "{$supplier->name} balance differs from our ledger",
            "At {$at} (Malaysia time) {$supplier->name} reported {$fmt((string) $reading->reported_balance)}; our supplier ledger said {$fmt((string) $reading->ledger_balance)} at the same moment "
            ."(difference {$fmt($reading->difference())}, the same on the reading before). "
            .'Lower at the supplier means a charge we did not record (for example a late supplier success); higher means money returned or a top-up not yet recorded. '
            .($needsReview > 0 ? "{$needsReview} order(s) or combo leg(s) in Needs Review may explain part of it. " : '')
            .'Find the transaction in the supplier\'s history, then record a transfer or a manual adjustment in the supplier ledger. Readings: Admin → Accounting → Suppliers.',
            'Supplier ledger',
        );
    }
}
