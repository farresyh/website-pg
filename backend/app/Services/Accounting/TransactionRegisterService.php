<?php

namespace App\Services\Accounting;

use App\Services\Accounting\Register\CustomerRows;
use App\Services\Accounting\Register\OrderRows;
use App\Services\Accounting\Register\PartnerRows;
use App\Services\Accounting\Register\SupplierRows;
use Carbon\CarbonInterface;
use Illuminate\Pagination\LengthAwarePaginator;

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
 * ones left null, rather than forcing a lossy common unit. Each source's
 * rows are in `Register/`; a new kind of money movement is a method there.
 */
final class TransactionRegisterService
{
    public function __construct(
        private readonly OrderRows $orders,
        private readonly SupplierRows $suppliers,
        private readonly CustomerRows $customers,
        private readonly PartnerRows $partners,
    ) {}

    /**
     * @return list<array{date: string, type: string, reference: string, description: string, supplier: ?string, currency: string, gross_sen: ?int, fee_sen: ?int, cost_sen: ?int, net_sen: ?int, amount_foreign: ?string, status: string, funding_source: ?string, gateway_transaction_id: ?string}>
     */
    public function rows(?CarbonInterface $from, ?CarbonInterface $toExclusive, ?string $type = null): array
    {
        $rows = [
            ...$this->orders->rows($from, $toExclusive),
            ...$this->suppliers->rows($from, $toExclusive),
            ...$this->customers->rows($from, $toExclusive),
            ...$this->partners->rows($from, $toExclusive),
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
}
