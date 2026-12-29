<?php

namespace App\Services\Accounting;

use App\Services\Accounting\Register\CustomerRows;
use App\Services\Accounting\Register\OrderRows;
use App\Services\Accounting\Register\PartnerRows;
use App\Services\Accounting\Register\RegisterSource;
use App\Services\Accounting\Register\SupplierRows;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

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
 * rows are in `Register/`; a new kind of money movement is a `RegisterSource` there.
 *
 * The database finds, orders and pages the rows (2026-12-29 addendum,
 * decision 12): newest first, then by source, then by newest record, so the order
 * is total and a page or an export lists each row once.
 */
final class TransactionRegisterService
{
    public function __construct(
        private readonly OrderRows $orders,
        private readonly SupplierRows $suppliers,
        private readonly CustomerRows $customers,
        private readonly PartnerRows $partners,
    ) {}

    /** How many rows an export holds at once. */
    private const BATCH = 1000;

    /**
     * Every row of the range, a batch at a time: an export and the month-end
     * pack cover the whole range, never just the page on screen.
     *
     * @return LazyCollection<int, array{date: string, type: string, reference: string, description: string, supplier: ?string, currency: string, gross_sen: ?int, fee_sen: ?int, cost_sen: ?int, net_sen: ?int, amount_foreign: ?string, status: string, funding_source: ?string, gateway_transaction_id: ?string}>
     */
    public function rows(?CarbonInterface $from, ?CarbonInterface $toExclusive, ?string $type = null): LazyCollection
    {
        return LazyCollection::make(function () use ($from, $toExclusive, $type) {
            $sources = $this->sources($from, $toExclusive, $type);
            foreach (self::merged($sources, $from, $toExclusive)->chunk(self::BATCH) as $keys) {
                foreach (self::hydrate($sources, $keys->values()->collect()) as $row) {
                    yield $row;
                }
            }
        });
    }

    /** How many rows the range holds, without reading them. */
    public function count(?CarbonInterface $from, ?CarbonInterface $toExclusive, ?string $type = null): int
    {
        return array_sum(array_map(fn (RegisterSource $source) => $source->count($from, $toExclusive), $this->sources($from, $toExclusive, $type)));
    }

    /**
     * The whole range as CSV, on disk before anyone is given it: a failure
     * halfway is an error, never a file that looks complete. One transaction,
     * so every batch reads the same moment.
     *
     * @return resource rewound; the system deletes it when it is closed or the process ends
     */
    public function csvFile(?CarbonInterface $from, ?CarbonInterface $toExclusive, ?string $type = null): mixed
    {
        $file = tmpfile();
        DB::transaction(fn () => TransactionRegisterCsv::write($file, $this->rows($from, $toExclusive, $type)));
        rewind($file);

        return $file;
    }

    /** @return LengthAwarePaginator<int, array<string, mixed>> */
    public function paginate(?CarbonInterface $from, ?CarbonInterface $toExclusive, ?string $type, int $page, int $perPage = 20): LengthAwarePaginator
    {
        $sources = $this->sources($from, $toExclusive, $type);

        return new LengthAwarePaginator(
            self::hydrate($sources, self::page($sources, $from, $toExclusive, ($page - 1) * $perPage, $perPage)),
            $this->count($from, $toExclusive, $type),
            $perPage,
            $page,
        );
    }

    /** @return list<RegisterSource> in the order rows of one instant are listed */
    private function sources(?CarbonInterface $from, ?CarbonInterface $toExclusive, ?string $type): array
    {
        return array_values(array_filter(
            [...$this->orders->sources(), ...$this->suppliers->sources(), ...$this->customers->sources(), ...$this->partners->sources()],
            fn (RegisterSource $source) => ($type === null || $source->type === $type) && (! $source->undated || ($from === null && $toExclusive === null)),
        ));
    }

    /**
     * One page's records, found by the database. Each source gives only as
     * many as the page could need.
     *
     * @param  list<RegisterSource>  $sources
     * @return Collection<int, object{at: string, id: int, source: int}>
     */
    private static function page(array $sources, ?CarbonInterface $from, ?CarbonInterface $toExclusive, int $offset, int $limit): Collection
    {
        /** @var ?Builder $union */
        $union = null;
        foreach ($sources as $i => $source) {
            $keys = $source->keys($from, $toExclusive)->selectRaw("{$i} as source")->limit($offset + $limit);
            $union = $union === null ? $keys : $union->unionAll($keys);
        }

        return $union === null ? collect() : $union->orderByDesc('at')->orderBy('source')->orderByDesc('id')->offset($offset)->limit($limit)->get();
    }

    /**
     * Every record in the same order as the pages. Each source is read a batch
     * at a time and on its own, so a source with few rows is searched once,
     * not once per batch of the long ones.
     *
     * @param  list<RegisterSource>  $sources
     * @return LazyCollection<int, object{at: string, id: int, source: int}>
     */
    private static function merged(array $sources, ?CarbonInterface $from, ?CarbonInterface $toExclusive): LazyCollection
    {
        return LazyCollection::make(function () use ($sources, $from, $toExclusive) {
            $streams = array_map(fn (RegisterSource $source) => (function () use ($source, $from, $toExclusive) {
                $last = null;
                do {
                    $keys = $source->keys($from, $toExclusive, $last)->limit(self::BATCH)->get();
                    yield from $keys->all();
                    $last = $keys->last();
                } while ($keys->count() === self::BATCH);
            })(), $sources);

            while (true) {
                $next = null;
                foreach ($streams as $i => $stream) {
                    // The first source wins a tie, as in a page.
                    if ($stream->valid() && ($next === null || $stream->current()->at > $streams[$next]->current()->at)) {
                        $next = $i;
                    }
                }
                if ($next === null) {
                    return;
                }
                $key = $streams[$next]->current();
                $key->source = $next;
                yield $key;
                $streams[$next]->next();
            }
        });
    }

    /**
     * @param  list<RegisterSource>  $sources
     * @param  Collection<int, object{at: string, id: int, source: int}>  $keys
     * @return list<array<string, mixed>> the keys' rows, in the keys' order
     */
    private static function hydrate(array $sources, Collection $keys): array
    {
        $rows = $keys->groupBy('source')->map(fn (Collection $group, int $source) => $sources[$source]->rows($group->map(fn (object $key) => (int) $key->id)->all()));

        // Decision 24: every row type carries the column, null where no gateway was involved.
        return $keys->map(fn (object $key) => $rows[$key->source][$key->id] + ['gateway_transaction_id' => null])->all();
    }
}
