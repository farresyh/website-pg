<?php

namespace App\Support;

/** One CSV document in memory, so a download and the month-end pack write the same bytes. */
final class Csv
{
    /** @param  iterable<list<scalar|null>>  $rows */
    public static function toString(array $header, iterable $rows): string
    {
        $out = fopen('php://temp', 'r+');
        fputcsv($out, $header, escape: '');
        foreach ($rows as $row) {
            fputcsv($out, $row, escape: '');
        }
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    /** Sen as ringgit with two decimals; blank for a missing figure. */
    public static function rm(?int $sen): string
    {
        return $sen === null ? '' : number_format($sen / 100, 2, '.', '');
    }
}
