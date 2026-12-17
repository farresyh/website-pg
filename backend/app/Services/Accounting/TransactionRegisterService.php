<?php

namespace App\Services\Accounting;

use App\Models\Affiliate;
use App\Models\Clipper;
use App\Models\LedgerEntry;
use App\Models\MembershipCheckoutAttempt;
use App\Models\MembershipFeeRecord;
use App\Models\Order;
use App\Models\Reseller;
use App\Models\ResellerRebateMilestone;
use App\Models\SupplierLedgerEntry;
use App\Models\SupplierTransfer;
use App\Models\Voucher;
use App\Models\VoucherCashRefund;
use App\Models\WalletTopupAttempt;
use App\Models\Withdrawal;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Order\PaymentStatus;
use App\Services\Report\ReportService;
use App\Services\Reseller\WalletEntryType;
use App\Services\Reseller\WalletTopupAttemptStatus;
use App\Services\Withdrawal\WithdrawalStatus;
use App\Support\MalaysiaTime;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;

/**
 * ADR-083 decision 9 (+ 2026-09-28 addenda): the "nothing is ever lost"
 * artifact the year-end professional works from — one row per
 * money-moving event across eight otherwise-separate sources (paid
 * orders, supplier funding transfers, supplier manual corrections,
 * supplier REFUND entries, issued vouchers, membership fee payments,
 * reseller wallet top-ups, and completed withdrawal payouts). Read-only:
 * this never writes anything, only projects existing rows into one flat,
 * exportable shape.
 *
 * The last three sources were a real gap, not a deliberate omission:
 * membership/wallet-topup cash inflows and affiliate withdrawal payouts
 * are real money moving through the company bank account, but had no
 * row here at all — only aggregated in the Monthly Summary (membership)
 * or matched per-transaction in CHIP Settlements (membership + wallet
 * top-up), never listed in the one screen meant to be a complete,
 * downloadable record for the year-end professional. Found during a
 * founder walkthrough of exactly this question ("if an auditor asks why
 * a reseller paid us RM300, what does the register show?").
 *
 * A single flat schema can't carry every source's native columns
 * (an order's gross/fee/cost/net is MYR sen; a transfer's amount is a
 * foreign-currency decimal) — every row carries every column, unused
 * ones left null, rather than forcing a lossy common unit.
 */
final class TransactionRegisterService
{
    /**
     * @return list<array{date: string, type: string, reference: string, description: string, supplier: ?string, currency: string, gross_sen: ?int, fee_sen: ?int, cost_sen: ?int, net_sen: ?int, amount_foreign: ?string, status: string, funding_source: ?string, gateway_transaction_id: ?string}>
     */
    public function rows(?CarbonInterface $from, ?CarbonInterface $toExclusive, ?string $type = null): array
    {
        $rows = [
            ...$this->orderRows($from, $toExclusive),
            ...$this->orderRecognitionRows($from, $toExclusive),
            ...$this->orderProfitCorrectionRows($from, $toExclusive),
            ...$this->supplierTransferRows($from, $toExclusive),
            ...$this->supplierAdjustmentRows($from, $toExclusive),
            ...$this->supplierRefundRows($from, $toExclusive),
            ...$this->voucherRows($from, $toExclusive),
            ...$this->voucherCashRefundRows($from, $toExclusive),
            ...$this->membershipRows($from, $toExclusive),
            ...$this->walletTopupRows($from, $toExclusive),
            ...$this->walletManualCreditRows($from, $toExclusive),
            ...$this->walletClosureRows($from, $toExclusive),
            ...$this->walletRefundRows($from, $toExclusive),
            ...$this->walletRebateRows($from, $toExclusive),
            ...$this->withdrawalRows($from, $toExclusive),
        ];

        // Decision 24: every row type carries the column, null where no gateway was involved.
        $rows = array_map(fn (array $row) => $row + ['gateway_transaction_id' => null], $rows);
        usort($rows, fn (array $a, array $b) => $b['date'] <=> $a['date']);

        if ($type !== null) {
            $rows = array_values(array_filter($rows, fn (array $row) => $row['type'] === $type));
        }

        return $rows;
    }

    /**
     * ADR-083 2026-09-28 addendum: real backend pagination for the
     * admin screen (the CSV export keeps using the unpaginated `rows()`
     * above — a year-end export must cover the whole filtered range,
     * never just the page on screen).
     *
     * `ponytail`: this pages an already-fully-built, already-sorted PHP
     * array (`array_slice`), not a SQL-level `UNION` across the five
     * sources — verified fine against real production volume before
     * shipping (27 paid orders + 5 supplier transfers + 0 refunds + 4
     * Path-B vouchers ≈ 36 total rows as of 2026-09-28). Revisit with a
     * real `UNION` query once paid-order volume approaches ~10k rows —
     * don't just trust this note indefinitely, re-verify the row count
     * first.
     *
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function paginate(?CarbonInterface $from, ?CarbonInterface $toExclusive, ?string $type, int $page, int $perPage = 20): LengthAwarePaginator
    {
        $all = $this->rows($from, $toExclusive, $type);

        return new LengthAwarePaginator(
            array_slice($all, ($page - 1) * $perPage, $perPage),
            count($all),
            $perPage,
            $page,
        );
    }

    /** @return list<array<string, mixed>> */
    private function orderRows(?CarbonInterface $from, ?CarbonInterface $toExclusive): array
    {
        $orders = Order::query()
            // effectiveCostPriceSen() reads combo legs and, for a partial, its compensation.
            ->with(['supplier', 'deliveryLegs.componentPackage:id,cost_price', 'voucher', 'voucherRedemption'])
            ->where('is_test', false)
            ->where('payment_status', PaymentStatus::Paid->value)
            ->when($from, fn ($q) => $q->where('paid_at', '>=', $from))
            ->when($toExclusive, fn ($q) => $q->where('paid_at', '<', $toExclusive))
            ->get();

        // `Order.platform_profit` is stamped at checkout time, before the
        // delivery outcome is known — reading it directly here would be
        // the exact anti-pattern ReportService::profitTotals() and
        // DashboardService::summary() both exist to avoid (a
        // paid-but-undelivered — or never-delivered — order would show a
        // "net" it never actually earned). `ledger_entries` (type
        // order_profit, credited only on delivery, ADR-024) is the real
        // source of truth; batch-fetched here rather than N+1 queries.
        // ADR-083 2026-10-18 addendum: only the automatic credit
        // (`reason` null — at most one per order, the `dedupe_key`
        // backstop). A manual correction is its own row in
        // `orderProfitCorrectionRows()`, dated when it was made.
        $realizedProfitByOrderId = LedgerEntry::query()
            ->where('type', 'order_profit')
            ->where('owner_type', LedgerOwnerType::Platform->value)
            ->where('reference_type', 'order')
            ->whereNull('reason')
            ->whereIn('reference_id', $orders->pluck('id'))
            ->selectRaw('reference_id, SUM(amount) as total')
            ->groupBy('reference_id')
            ->pluck('total', 'reference_id');

        return $orders
            ->map(fn (Order $order) => [
                'date' => $order->paid_at?->toIso8601String() ?? $order->created_at->toIso8601String(),
                // ADR-127 P1: cost and net appear here only when the order was
                // recognised in its paid month; otherwise they are their own
                // `order_recognised` row, so this month's export never changes later.
                'type' => 'order',
                'reference' => $order->order_number,
                'description' => 'Order '.$order->order_number,
                'supplier' => $order->supplier?->name,
                // ADR-154 2026-12-17 pre-launch addendum, point 9: a foreign order names what the payer
                // was charged, as a supplier transfer does; every *_sen column stays the MYR book.
                'currency' => $order->expectedCharge()->currency,
                'gross_sen' => $order->selling_price,
                // ADR-083 2026-11-25 addendum, decision 10: what the customer was charged, and how it got there.
                'voucher_applied_sen' => (int) $order->voucher_discount,
                'promo_sen' => (int) $order->promo_discount_sen,
                'charged_sen' => (int) $order->final_amount,
                'gateway_transaction_id' => $order->fundingSource() === $order->payment_gateway ? $order->payment_ref : null,
                'fee_sen' => $order->transaction_fee,
                // 2026-09-30 audit fix: `cost_price` is a checkout-time
                // catalog snapshot, not proof the supplier was actually
                // charged — `SupplierFundingService::recordOrderDrawdown()`
                // only ever runs on a *successful* delivery
                // (`OrderFulfillmentService::fulfill()`'s success branch).
                // A paid-but-undelivered/failed order never drew down real
                // supplier cost, so showing `cost_price` here would invent
                // a COGS figure that was never actually spent — the same
                // `delivery_status = Delivered` gate
                // `MonthlyAccountingSummaryService::cogs()` already uses.
                // ADR-094 decision 41: a partial delivery drew down only its delivered legs.
                // §16 item 115: the cost its profit used (ADR-111), never the checkout estimate.
                'cost_sen' => self::recognisedInPaidMonth($order) ? $order->effectiveCostPriceSen() : null,
                // ADR-134 decision 13: the rate that cost is at, market before ADR-134, landed after.
                'cost_rate' => self::recognisedInPaidMonth($order) ? $order->cost_rate : null,
                'net_sen' => self::recognisedInPaidMonth($order) ? (int) ($realizedProfitByOrderId[$order->id] ?? 0) : 0,
                'amount_foreign' => $order->isForeign() ? Money::decimal($order->expectedCharge()) : null,
                'status' => 'active',
                // 2026-09-30 audit fix: a reseller wallet-paid order's
                // `gross_sen` is spend from an *already-collected* wallet
                // balance, not a fresh bank inflow the way a CHIP-paid
                // order's is — summing the Gross column across both kinds
                // double-counts the same cash. This surfaces the
                // distinction as its own machine-readable field (mirrors
                // `status` already being a column, not text baked into
                // `description`) rather than a free-text label.
                'funding_source' => $order->fundingSource(),
            ])
            ->all();
    }

    /**
     * ADR-127 P1: an order recognised in a later month than it was paid
     * (a joki, a manual or late delivery, a late settlement) gets its cost
     * and net here, dated when it was recognised; its `order` row keeps
     * only the money received.
     *
     * @return list<array<string, mixed>>
     */
    private function orderRecognitionRows(?CarbonInterface $from, ?CarbonInterface $toExclusive): array
    {
        $orders = Order::query()
            ->with(['supplier', 'deliveryLegs.componentPackage:id,cost_price', 'voucher', 'voucherRedemption'])
            ->where('is_test', false)
            ->where('payment_status', PaymentStatus::Paid->value)
            ->whereNotNull('recognised_at')
            ->when($from, fn ($q) => $q->where('recognised_at', '>=', $from))
            ->when($toExclusive, fn ($q) => $q->where('recognised_at', '<', $toExclusive))
            ->get()
            ->reject(fn (Order $order) => self::recognisedInPaidMonth($order));

        $realizedProfitByOrderId = LedgerEntry::query()
            ->where('type', 'order_profit')
            ->where('owner_type', LedgerOwnerType::Platform->value)
            ->where('reference_type', 'order')
            ->whereNull('reason')
            ->whereIn('reference_id', $orders->pluck('id'))
            ->selectRaw('reference_id, SUM(amount) as total')
            ->groupBy('reference_id')
            ->pluck('total', 'reference_id');

        return $orders
            ->map(fn (Order $order) => [
                'date' => $order->recognised_at->toIso8601String(),
                'type' => 'order_recognised',
                'reference' => $order->order_number,
                'description' => 'Order '.$order->order_number.' recognised (paid '.$order->paid_at->copy()->setTimezone(MalaysiaTime::TIMEZONE)->format('j M Y').')',
                'supplier' => $order->supplier?->name,
                'currency' => 'MYR',
                'gross_sen' => null,
                'fee_sen' => null,
                'cost_sen' => $order->effectiveCostPriceSen(),
                'cost_rate' => $order->cost_rate,
                'net_sen' => (int) ($realizedProfitByOrderId[$order->id] ?? 0),
                'amount_foreign' => null,
                'status' => 'active',
                'funding_source' => $order->fundingSource(),
            ])
            ->values()
            ->all();
    }

    private static function recognisedInPaidMonth(Order $order): bool
    {
        return $order->recognised_at !== null && $order->paid_at !== null
            && $order->recognised_at->copy()->setTimezone(MalaysiaTime::TIMEZONE)->format('Y-m') === $order->paid_at->copy()->setTimezone(MalaysiaTime::TIMEZONE)->format('Y-m');
    }

    /**
     * ADR-083 2026-10-18 addendum: a manual platform `order_profit`
     * correction (a ledger row with a `reason`, e.g. order 15's −10 sen
     * ADR-105 fix) is its own row, dated at its own `created_at` — the
     * same "never rewrite history" rule `supplierAdjustmentRows()`
     * follows. A correction made after a month closes lands in the month
     * it was made (MPERS s.10 / IAS 8: an immaterial error is corrected
     * in the current period), so a closed month's export never changes.
     * Per order, the order row plus these rows = the platform ledger sum.
     *
     * @return list<array<string, mixed>>
     */
    private function orderProfitCorrectionRows(?CarbonInterface $from, ?CarbonInterface $toExclusive): array
    {
        $entries = LedgerEntry::query()
            ->where('type', 'order_profit')
            ->where('owner_type', LedgerOwnerType::Platform->value)
            ->where('reference_type', 'order')
            ->whereNotNull('reason')
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($toExclusive, fn ($q) => $q->where('created_at', '<', $toExclusive))
            ->get();

        $orderNumbersById = Order::query()
            ->whereIn('id', $entries->pluck('reference_id')->unique())
            ->where('is_test', false)
            ->pluck('order_number', 'id');

        return $entries
            ->filter(fn (LedgerEntry $entry) => $orderNumbersById->has($entry->reference_id))
            ->map(fn (LedgerEntry $entry) => [
                'date' => $entry->created_at->toIso8601String(),
                'type' => 'order_profit_correction',
                'reference' => $orderNumbersById[$entry->reference_id],
                'description' => "Order profit correction (ledger entry #{$entry->id}) — {$entry->reason}",
                'supplier' => null,
                'currency' => 'MYR',
                'gross_sen' => null,
                'fee_sen' => null,
                'cost_sen' => null,
                'net_sen' => $entry->amount,
                'amount_foreign' => null,
                'status' => 'active',
                'funding_source' => null,
            ])
            ->values()
            ->all();
    }

    /**
     * ADR-083 2026-09-28 addendum: a voided transfer's own row **keeps
     * its original recorded figures** (`net_sen` computed exactly as
     * before, never zeroed/blanked) — only `status` changes to
     * `'voided'`. Real double-entry practice never rewrites a historical
     * entry in place; the actual cancellation is the `VOID_REVERSAL`
     * ledger entry, which shows up as its own row via
     * `supplierAdjustmentRows()` below, dated when the void happened.
     * Zeroing the original here would erase the fact that RM X was
     * once genuinely recorded as moving.
     *
     * @return list<array<string, mixed>>
     */
    private function supplierTransferRows(?CarbonInterface $from, ?CarbonInterface $toExclusive): array
    {
        return SupplierTransfer::query()
            ->with('supplier')
            // ADR-083 2026-10-10 addendum, decision 15: dated by the KL day
            // the money left the bank, as a UTC instant like every other row.
            ->when($from, fn ($q) => $q->where('transferred_on', '>=', $from->copy()->setTimezone(MalaysiaTime::TIMEZONE)->toDateString()))
            ->when($toExclusive, fn ($q) => $q->where('transferred_on', '<', $toExclusive->copy()->setTimezone(MalaysiaTime::TIMEZONE)->toDateString()))
            ->get()
            ->map(fn (SupplierTransfer $transfer) => [
                'date' => Carbon::parse($transfer->transferred_on->toDateString(), MalaysiaTime::TIMEZONE)->utc()->toIso8601String(),
                'type' => 'supplier_transfer',
                'reference' => $transfer->reference_no ?? "Transfer #{$transfer->id}",
                'description' => 'Supplier top-up — '.($transfer->supplier?->name ?? 'unknown supplier'),
                'supplier' => $transfer->supplier?->name,
                'currency' => $transfer->currency,
                'gross_sen' => null,
                'fee_sen' => $transfer->fee_myr,
                'cost_sen' => null,
                'net_sen' => -($transfer->amount_myr_sent + $transfer->fee_myr),
                'amount_foreign' => $transfer->amount_foreign_received,
                'status' => $transfer->voided_at !== null ? 'voided' : 'active',
                'funding_source' => null,
            ])
            ->all();
    }

    /**
     * ADR-083 2026-09-28 addendum: every `MANUAL_ADJUSTMENT`/
     * `VOID_REVERSAL` ledger entry against a transfer becomes its own
     * register row, dated at the entry's **own** `created_at` — not the
     * original transfer's date. A correction made this month against a
     * three-month-old transfer belongs in this month's range, not
     * silently attributed to the original transfer's period. This is
     * the fix for decision 9's "nothing is ever lost" premise not
     * previously holding for the one row-type that actually gets
     * corrected after the fact.
     *
     * `net_sen` stays null — this is an FX-side ledger correction, never
     * a new RM outflow, so inventing an RM figure here would be wrong.
     *
     * @return list<array<string, mixed>>
     */
    private function supplierAdjustmentRows(?CarbonInterface $from, ?CarbonInterface $toExclusive): array
    {
        return SupplierLedgerEntry::query()
            ->with('supplier')
            ->whereIn('type', [SupplierLedgerEntryType::ManualAdjustment->value, SupplierLedgerEntryType::VoidReversal->value])
            ->where('reference_type', 'supplier_transfer')
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($toExclusive, fn ($q) => $q->where('created_at', '<', $toExclusive))
            ->get()
            ->map(fn (SupplierLedgerEntry $entry) => [
                'date' => $entry->created_at->toIso8601String(),
                'type' => 'supplier_adjustment',
                'reference' => "Adjustment #{$entry->id} (Transfer #{$entry->reference_id})",
                'description' => ($entry->type === SupplierLedgerEntryType::VoidReversal->value ? 'Void reversal' : 'Manual adjustment').' — '.$entry->reason,
                'supplier' => $entry->supplier?->name,
                'currency' => $entry->currency,
                'gross_sen' => null,
                'fee_sen' => null,
                'cost_sen' => null,
                'net_sen' => null,
                'amount_foreign' => (string) $entry->amount,
                'status' => 'active',
                'funding_source' => null,
            ])
            ->all();
    }

    /** @return list<array<string, mixed>> */
    private function supplierRefundRows(?CarbonInterface $from, ?CarbonInterface $toExclusive): array
    {
        return SupplierLedgerEntry::query()
            ->with('supplier')
            ->where('type', SupplierLedgerEntryType::Refund->value)
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($toExclusive, fn ($q) => $q->where('created_at', '<', $toExclusive))
            ->get()
            ->map(fn (SupplierLedgerEntry $entry) => [
                'date' => $entry->created_at->toIso8601String(),
                'type' => 'supplier_refund',
                'reference' => "Ledger entry #{$entry->id}",
                'description' => 'Supplier refund — '.($entry->supplier?->name ?? 'unknown supplier').($entry->reason ? " ({$entry->reason})" : ''),
                'supplier' => $entry->supplier?->name,
                'currency' => $entry->currency,
                'gross_sen' => null,
                'fee_sen' => null,
                'cost_sen' => null,
                'net_sen' => null,
                'amount_foreign' => $entry->amount,
                'status' => 'active',
                'funding_source' => null,
            ])
            ->all();
    }

    /**
     * ADR-004 2026-11-12 addendum, decision 7: a customer-cash voucher paid
     * out by bank transfer — cash out, like a reseller closure refund. The
     * voucher's own `voucher_issued` row stays; this one settles it.
     *
     * @return list<array<string, mixed>>
     */
    private function voucherCashRefundRows(?CarbonInterface $from, ?CarbonInterface $toExclusive): array
    {
        return VoucherCashRefund::query()
            ->with('voucher:id,code')
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($toExclusive, fn ($q) => $q->where('created_at', '<', $toExclusive))
            ->get()
            ->map(fn (VoucherCashRefund $refund) => [
                'date' => $refund->created_at->toIso8601String(),
                'type' => 'voucher_cash_refund',
                'reference' => $refund->voucher->code,
                'description' => "Voucher refunded by bank transfer on {$refund->transferred_on->toDateString()}, bank ref {$refund->bank_reference} — {$refund->reason}",
                'supplier' => null,
                'currency' => 'MYR',
                'gross_sen' => null,
                'fee_sen' => null,
                'cost_sen' => null,
                'net_sen' => -$refund->amount_sen,
                'amount_foreign' => null,
                'status' => 'active',
                'funding_source' => null,
            ])
            ->all();
    }

    /** @return list<array<string, mixed>> */
    private function voucherRows(?CarbonInterface $from, ?CarbonInterface $toExclusive): array
    {
        return Voucher::query()
            // ADR-004 Path B only — a compensation voucher IS a
            // money-moving liability event; a standalone admin-issued
            // (Path A) voucher is a business decision, not a
            // checkout-generated one.
            ->compensation()
            ->whereHas('sourceOrder', fn ($o) => $o->where('is_test', false))
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($toExclusive, fn ($q) => $q->where('created_at', '<', $toExclusive))
            ->get()
            ->map(fn (Voucher $voucher) => [
                'date' => $voucher->created_at->toIso8601String(),
                'type' => 'voucher_issued',
                'reference' => $voucher->code,
                'description' => 'Voucher issued'.($voucher->reason ? " — {$voucher->reason}" : ''),
                'supplier' => null,
                'currency' => 'MYR',
                'gross_sen' => null,
                'fee_sen' => null,
                'cost_sen' => null,
                'net_sen' => -$voucher->amount,
                'amount_foreign' => null,
                'status' => 'active',
                'funding_source' => null,
            ])
            ->all();
    }

    /**
     * 2026-09-28 register-completeness addendum: a real customer-membership
     * fee payment (`MembershipFeeRecord`, ADR-027) — the Monthly Summary
     * already sums these into "Membership revenue" (decision 8), but no
     * row for one ever existed here.
     *
     * 2026-09-30 audit fix: `net_sen` used to just equal `gross_sen`
     * (`amount_sen` — the plan price, e.g. RM19.90) because no fee was
     * tracked here at all. The real CHIP transaction fee (e.g. RM1.00,
     * making the customer's actual charge RM20.90) already exists on
     * `MembershipCheckoutAttempt.total_charged_sen`/`fee_sen` (confusingly
     * named — `fee_sen` there is the *plan* fee, not CHIP's fee; the real
     * CHIP fee is `total_charged_sen - fee_sen`, exactly the computation
     * `SettlementReconciliationService::resolveMatch()` already does).
     * `MembershipFeeService::recordFeePaid()` writes the attempt's own
     * `subscription_number` into `MembershipFeeRecord.idempotency_key`
     * (see `MembershipSubscriptionService::completePaidAttempt()`) — the
     * reliable join key between the two tables. An admin-issued/free fee
     * record (no real CHIP checkout, e.g. a comped membership) has no
     * matching attempt — `gross_sen`/`fee_sen` fall back to the
     * fee-less shape rather than guessing.
     *
     * @return list<array<string, mixed>>
     */
    private function membershipRows(?CarbonInterface $from, ?CarbonInterface $toExclusive): array
    {
        $records = MembershipFeeRecord::query()
            ->with(['membership', 'membershipPlan'])
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($toExclusive, fn ($q) => $q->where('created_at', '<', $toExclusive))
            ->get();

        $attemptsBySubscriptionNumber = MembershipCheckoutAttempt::query()
            ->whereIn('subscription_number', $records->pluck('idempotency_key')->filter()->unique())
            ->get(['subscription_number', 'gateway', 'payment_ref', 'total_charged_sen', 'fee_sen'])
            ->keyBy('subscription_number');

        return $records
            ->map(function (MembershipFeeRecord $record) use ($attemptsBySubscriptionNumber) {
                $attempt = $attemptsBySubscriptionNumber->get($record->idempotency_key);
                $grossSen = $attempt?->total_charged_sen ?? $record->amount_sen;
                $chipFeeSen = $attempt !== null ? $attempt->total_charged_sen - $attempt->fee_sen : null;

                return [
                    'date' => $record->created_at->toIso8601String(),
                    'type' => 'membership_payment',
                    'reference' => "Membership Fee #{$record->id}",
                    'description' => 'Membership fee — '.($record->membership?->email ?? 'unknown member').' ('.($record->membershipPlan?->name ?? 'unknown plan').')'.($record->reason ? " — {$record->reason}" : ''),
                    'supplier' => null,
                    'currency' => 'MYR',
                    'gross_sen' => $grossSen,
                    'fee_sen' => $chipFeeSen,
                    'cost_sen' => null,
                    'net_sen' => $record->amount_sen,
                    'amount_foreign' => null,
                    'status' => 'active',
                    'funding_source' => $attempt?->gateway,
                    'gateway_transaction_id' => $attempt?->payment_ref,
                ];
            })
            ->all();
    }

    /**
     * 2026-09-28 register-completeness addendum: a completed reseller
     * wallet top-up (`WalletTopupAttempt`, ADR-073) — real cash into the
     * company bank account via CHIP, but a **liability** (usable reseller
     * spend credit), never sales revenue. CHIP Settlements already
     * matches these per-transaction; this is the first time one gets a
     * row in the "nothing is ever lost" register itself. Only `Paid`
     * attempts represent real money — a `pending`/`failed`/`expired`
     * attempt never touched the bank account.
     *
     * @return list<array<string, mixed>>
     */
    private function walletTopupRows(?CarbonInterface $from, ?CarbonInterface $toExclusive): array
    {
        // Dated by the wallet credit, the same fact the wallet balance and
        // the CHIP-unsettled asset read (ADR-127 F5), not the attempt's start.
        return WalletTopupAttempt::query()
            ->with(['reseller', 'ledgerCredit'])
            ->where('status', WalletTopupAttemptStatus::Paid->value)
            ->whereHas('ledgerCredit', fn ($q) => $q
                ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
                ->when($toExclusive, fn ($q) => $q->where('created_at', '<', $toExclusive)))
            ->get()
            ->map(fn (WalletTopupAttempt $topup) => [
                'date' => $topup->ledgerCredit->created_at->toIso8601String(),
                'type' => 'reseller_wallet_topup',
                'reference' => $topup->reference,
                'description' => 'Reseller wallet top-up — '.($topup->reseller?->business_name ?? 'unknown reseller'),
                'supplier' => null,
                'currency' => 'MYR',
                'gross_sen' => $topup->total_charged_sen,
                'fee_sen' => $topup->total_charged_sen - $topup->amount_sen,
                'cost_sen' => null,
                'net_sen' => $topup->amount_sen,
                'amount_foreign' => null,
                'status' => 'active',
                // Decision 24: the gateway the top-up was paid on.
                'funding_source' => $topup->gateway,
                'gateway_transaction_id' => $topup->chip_payment_ref,
            ])
            ->all();
    }

    /**
     * ADR-131 decision 17: an admin manual credit of a reseller's wallet is a bank transfer
     * that came in, with no CHIP attempt behind it, so `walletTopupRows()` never saw it.
     * A `wallet_topup` ledger row not tied to an attempt (no reference, or the proof file
     * of the credit itself) is the cash-in; a CHIP credit is never listed twice.
     *
     * @return list<array<string, mixed>>
     */
    private function walletManualCreditRows(?CarbonInterface $from, ?CarbonInterface $toExclusive): array
    {
        $entries = LedgerEntry::query()
            ->where('owner_type', LedgerOwnerType::ResellerWallet->value)
            ->where('type', 'wallet_topup')
            ->where(fn ($q) => $q->whereNull('reference_type')->orWhere('reference_type', '!=', 'wallet_topup_attempt'))
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($toExclusive, fn ($q) => $q->where('created_at', '<', $toExclusive))
            ->get();

        $names = Reseller::withTrashed()->whereIn('id', $entries->pluck('owner_id')->unique())->pluck('business_name', 'id');

        return $entries
            ->map(fn (LedgerEntry $entry) => [
                'date' => $entry->created_at->toIso8601String(),
                'type' => 'reseller_wallet_manual_credit',
                'reference' => 'Ledger entry #'.$entry->id,
                'description' => 'Reseller balance credited by hand (bank transfer) — '.($names[$entry->owner_id] ?? 'unknown reseller'),
                'supplier' => null,
                'currency' => 'MYR',
                'gross_sen' => $entry->amount,
                'fee_sen' => 0,
                'cost_sen' => null,
                'net_sen' => $entry->amount,
                'amount_foreign' => null,
                'status' => 'active',
                'funding_source' => null,
            ])
            ->all();
    }

    /**
     * ADR-131 decision 17: the refund sent to a reseller whose account was closed. Cash
     * leaves, dated by the debit (written the day the transfer is recorded, decision 14);
     * the bank reference is in the entry's reason.
     *
     * @return list<array<string, mixed>>
     */
    private function walletClosureRows(?CarbonInterface $from, ?CarbonInterface $toExclusive): array
    {
        $entries = LedgerEntry::query()
            ->where('owner_type', LedgerOwnerType::ResellerWallet->value)
            ->where('type', 'wallet_closure_refund')
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($toExclusive, fn ($q) => $q->where('created_at', '<', $toExclusive))
            ->get();

        $names = Reseller::withTrashed()->whereIn('id', $entries->pluck('owner_id')->unique())->pluck('business_name', 'id');

        return $entries
            ->map(fn (LedgerEntry $entry) => [
                'date' => $entry->created_at->toIso8601String(),
                'type' => 'reseller_wallet_closure',
                'reference' => 'Ledger entry #'.$entry->id,
                'description' => 'Reseller account closed, balance refunded — '.($names[$entry->owner_id] ?? 'unknown reseller').'. '.$entry->reason,
                'supplier' => null,
                'currency' => 'MYR',
                'gross_sen' => null,
                'fee_sen' => null,
                'cost_sen' => null,
                'net_sen' => $entry->amount,
                'amount_foreign' => null,
                'status' => 'active',
                'funding_source' => null,
            ])
            ->all();
    }

    /**
     * 2026-09-30 audit fix: a failed order that already drew from a
     * reseller's wallet gets refunded via a `wallet_refund` ledger entry
     * (`Order::isAlreadyRefundedToWallet()`, ADR-073) — real money moving
     * back into the reseller's usable balance. `orderRows()` deliberately
     * keeps the original order's `gross_sen`/`cost_sen` untouched (the
     * sale/attempt genuinely happened, same "never rewrite history in
     * place" discipline `supplierTransferRows()` already follows for a
     * voided transfer) — this is the row that makes the refund itself
     * visible, mirroring `supplierRefundRows()`'s own shape. Before this,
     * a failed wallet-paid order looked exactly like a normal completed
     * sale here, with no trace of the money going back.
     *
     * @return list<array<string, mixed>>
     */
    private function walletRefundRows(?CarbonInterface $from, ?CarbonInterface $toExclusive): array
    {
        $entries = LedgerEntry::query()
            ->where('owner_type', LedgerOwnerType::ResellerWallet->value)
            ->where('type', 'wallet_refund')
            ->where('reference_type', 'order')
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($toExclusive, fn ($q) => $q->where('created_at', '<', $toExclusive))
            ->get();

        $orderNumbersById = Order::query()
            ->whereIn('id', $entries->pluck('reference_id')->unique())
            ->pluck('order_number', 'id');

        return $entries
            ->map(fn (LedgerEntry $entry) => [
                'date' => $entry->created_at->toIso8601String(),
                'type' => 'reseller_wallet_refund',
                'reference' => 'Ledger entry #'.$entry->id,
                'description' => 'Reseller wallet refund — Order '.($orderNumbersById[$entry->reference_id] ?? "#{$entry->reference_id}"),
                'supplier' => null,
                'currency' => 'MYR',
                'gross_sen' => null,
                'fee_sen' => null,
                'cost_sen' => null,
                'net_sen' => $entry->amount,
                'amount_foreign' => null,
                'status' => 'active',
                'funding_source' => null,
            ])
            ->all();
    }

    /**
     * ADR-139 (2026-11-09 review): a rebate claim credits Purchase Balance and a
     * closure forfeits the unspent part. Neither is cash, like `wallet_refund`,
     * but both move a wallet balance, so the year-end record lists them. The
     * claim's step and month come from its milestone (decision 43's wording).
     *
     * @return list<array<string, mixed>>
     */
    private function walletRebateRows(?CarbonInterface $from, ?CarbonInterface $toExclusive): array
    {
        $entries = LedgerEntry::query()
            ->where('owner_type', LedgerOwnerType::ResellerWallet->value)
            ->whereIn('type', [WalletEntryType::Rebate->value, WalletEntryType::RebateForfeit->value])
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($toExclusive, fn ($q) => $q->where('created_at', '<', $toExclusive))
            ->get();

        $names = Reseller::withTrashed()->whereIn('id', $entries->pluck('owner_id')->unique())->pluck('business_name', 'id');
        $milestones = ResellerRebateMilestone::query()->with('ladder')
            ->whereIn('id', $entries->where('type', WalletEntryType::Rebate->value)->pluck('reference_id'))->get()->keyBy('id');

        return $entries
            ->map(function (LedgerEntry $entry) use ($names, $milestones) {
                $name = $names[$entry->owner_id] ?? 'unknown reseller';
                $claim = $entry->type === WalletEntryType::Rebate->value;

                return [
                    'date' => $entry->created_at->toIso8601String(),
                    'type' => $claim ? 'reseller_rebate' : 'reseller_rebate_forfeit',
                    'reference' => 'Ledger entry #'.$entry->id,
                    'description' => $claim
                        ? 'Reseller rebate claimed — '.$name.self::rebateStep($milestones->get($entry->reference_id))
                        : 'Unspent rebate forfeited at account closure — '.$name,
                    'supplier' => null,
                    'currency' => 'MYR',
                    'gross_sen' => null,
                    'fee_sen' => null,
                    'cost_sen' => null,
                    'net_sen' => $entry->amount,
                    'amount_foreign' => null,
                    'status' => 'active',
                    'funding_source' => null,
                ];
            })
            ->all();
    }

    /** ", RM5,000.00 step (December 2026)" or ", monthly adjustment (December 2026)". */
    private static function rebateStep(?ResellerRebateMilestone $m): string
    {
        if ($m === null) {
            return '';
        }
        $month = $m->period->format('F Y');
        if ($m->kind !== ResellerRebateMilestone::KIND_STEP) {
            return ", monthly adjustment ({$month})";
        }

        return ', RM'.number_format(((int) ($m->ladder?->steps[$m->step - 1]['threshold_sen'] ?? 0)) / 100, 2)." step ({$month})";
    }

    /**
     * 2026-09-28 register-completeness addendum: a completed withdrawal
     * payout (`Withdrawal`) — real cash leaving the company bank account
     * to an affiliate. Only `Completed` (money actually sent, `processed_at`
     * set) counts; `Pending`/`Approved`/`Rejected` never moved real money.
     * Dated at `processed_at` (when the payout actually happened), not
     * `created_at` (when it was merely requested) — same "date it by the
     * real cash event" convention `orderRows()` uses (`paid_at`, not
     * `created_at`). The transfer day and bank reference are in the
     * description, like a voucher cash refund's (ADR-083 2026-11-25
     * addendum, decision 7); `assertTransferDate` keeps both in one month.
     * Affiliate names are batch-fetched to avoid an N+1,
     * matching `orderRows()`'s own realized-profit batching.
     *
     * @return list<array<string, mixed>>
     */
    private function withdrawalRows(?CarbonInterface $from, ?CarbonInterface $toExclusive): array
    {
        $withdrawals = Withdrawal::query()
            ->where('status', WithdrawalStatus::Completed->value)
            ->whereNotNull('processed_at')
            ->when($from, fn ($q) => $q->where('processed_at', '>=', $from))
            ->when($toExclusive, fn ($q) => $q->where('processed_at', '<', $toExclusive))
            ->get();

        $affiliateNamesById = Affiliate::query()
            ->whereIn('id', $withdrawals->where('owner_type', LedgerOwnerType::Affiliate->value)->pluck('owner_id')->unique())
            ->pluck('business_name', 'id');
        // ADR-148 T11: a clipper payout names the clipper.
        $clipperNamesById = Clipper::query()
            ->whereIn('id', $withdrawals->where('owner_type', LedgerOwnerType::Clipper->value)->pluck('owner_id')->unique())
            ->pluck('display_name', 'id');

        return $withdrawals
            ->map(fn (Withdrawal $withdrawal) => [
                'date' => $withdrawal->processed_at->toIso8601String(),
                'type' => 'withdrawal_payout',
                'reference' => "Withdrawal #{$withdrawal->id}",
                'description' => 'Withdrawal payout — '.match ($withdrawal->owner_type) {
                    LedgerOwnerType::Affiliate->value => $affiliateNamesById[$withdrawal->owner_id] ?? 'unknown affiliate',
                    LedgerOwnerType::Clipper->value => 'PekanClip clipper '.($clipperNamesById[$withdrawal->owner_id] ?? "#{$withdrawal->owner_id}"),
                    default => $withdrawal->owner_type,
                }
                    .($withdrawal->transferred_on !== null ? ", bank transfer on {$withdrawal->transferred_on->toDateString()}, bank ref {$withdrawal->bank_reference}" : ''),
                'supplier' => null,
                'currency' => 'MYR',
                'gross_sen' => null,
                'fee_sen' => null,
                'cost_sen' => null,
                'net_sen' => -$withdrawal->amount,
                'amount_foreign' => null,
                'status' => 'active',
                'funding_source' => null,
            ])
            ->all();
    }
}
