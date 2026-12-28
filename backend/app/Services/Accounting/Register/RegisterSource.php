<?php

namespace App\Services\Accounting\Register;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * One kind of money movement in the Transaction Register: which records are
 * rows, the instant each is dated by, and how a record reads as a row
 * (ADR-083 2026-12-29 addendum, decision 12). The database finds, orders and
 * pages the rows by this; only the records on hand become rows.
 */
final class RegisterSource
{
    /**
     * @param  string  $type  the row's `type`; two sources may share one
     * @param  Builder<covariant Model>  $records  every record that is a row, whatever its date
     * @param  string  $at  the row's instant (UTC), a column or SQL
     * @param  Closure(Collection<int, covariant Model>): (Closure(covariant Model): array<string, mixed>)  $rows  loads what a batch needs, then turns one record into its row
     * @param  bool  $undated  records whose own date is missing: rows only when no range is asked for
     */
    public function __construct(
        public readonly string $type,
        private readonly Builder $records,
        private readonly string $at,
        private readonly Closure $rows,
        public readonly bool $undated = false,
    ) {}

    /**
     * The records dated in the range, `at` and `id` only, newest first (both the same way round, so an index is read backwards).
     *
     * @param  ?object{at: string, id: int}  $after  only those past this one
     */
    public function keys(?CarbonInterface $from, ?CarbonInterface $toExclusive, ?object $after = null): QueryBuilder
    {
        $id = $this->records->getModel()->getQualifiedKeyName();

        return $this->dated($from, $toExclusive)
            // The plain <= lets the index start here; the pair beside it is the exact place.
            ->when($after, fn (QueryBuilder $q) => $q->whereRaw("{$this->at} <= ?", [$after->at])
                ->where(fn (QueryBuilder $q) => $q->whereRaw("{$this->at} < ?", [$after->at])->orWhere($id, '<', $after->id)))
            ->selectRaw("{$this->at} as at, {$id} as id")
            ->orderByRaw("{$this->at} DESC")->orderByDesc($id);
    }

    public function count(?CarbonInterface $from, ?CarbonInterface $toExclusive): int
    {
        return $this->dated($from, $toExclusive)->count();
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array<string, mixed>> by record id
     */
    public function rows(array $ids): array
    {
        $records = $this->records->getModel()->newQueryWithoutScopes()->whereIntegerInRaw($this->records->getModel()->getKeyName(), $ids)->get();
        $row = ($this->rows)($records);

        return $records->mapWithKeys(fn (Model $record) => [$record->getKey() => $row($record)])->all();
    }

    private function dated(?CarbonInterface $from, ?CarbonInterface $toExclusive): QueryBuilder
    {
        return (clone $this->records)->toBase()
            ->when($from, fn (QueryBuilder $q) => $q->whereRaw("{$this->at} >= ?", [$from->copy()->utc()->toDateTimeString()]))
            ->when($toExclusive, fn (QueryBuilder $q) => $q->whereRaw("{$this->at} < ?", [$toExclusive->copy()->utc()->toDateTimeString()]));
    }
}
