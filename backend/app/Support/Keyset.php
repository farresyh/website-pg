<?php

namespace App\Support;

use Closure;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;

/**
 * Reads a long list oldest first, a batch at a time, so memory holds one batch
 * however many rows match (ADR-083 2026-12-29 addendum, decision 12). Each
 * batch starts after the last row read, by the column and then the id, so a
 * row is read once however many share an instant. Index the column.
 */
final class Keyset
{
    /**
     * @param  EloquentBuilder<covariant Model>|Builder  $query  no order or limit of its own; a select must include the column and the id
     * @param  string  $column  a column of the query's own table that is never null in the rows it matches
     * @param  ?Closure  $prepare  given each batch before its rows are handed out (load relations here)
     */
    public static function lazy(EloquentBuilder|Builder $query, string $column, ?Closure $prepare = null, int $size = 1000): LazyCollection
    {
        $table = $query instanceof EloquentBuilder ? $query->getModel()->getTable() : $query->from;

        return LazyCollection::make(function () use ($query, $table, $column, $prepare, $size) {
            $after = null;
            do {
                /** @var Collection<int, Model|object> $batch */
                $batch = (clone $query)
                    // The plain >= lets the index start here; the pair below it is the exact place.
                    ->when($after, fn ($q) => $q->where("{$table}.{$column}", '>=', $after[0])->where(fn ($q) => $q
                        ->where("{$table}.{$column}", '>', $after[0])->orWhere("{$table}.id", '>', $after[1])))
                    ->orderBy("{$table}.{$column}")->orderBy("{$table}.id")
                    ->limit($size)->get();
                $last = $batch->last();
                $after = $last === null ? null : ($last instanceof Model ? [$last->getRawOriginal($column), $last->getRawOriginal('id')] : [$last->{$column}, $last->id]);
                $count = $batch->count();
                if ($prepare !== null && $count > 0) {
                    $prepare($batch);
                }
                // One by one, so the keys run on: `yield from` starts each batch at 0 again and collect() would then drop rows.
                foreach ($batch as $row) {
                    yield $row;
                }
            } while ($count === $size);
        });
    }
}
