<?php

namespace App\Support;

use Throwable;

/**
 * One CSV document in memory, so a download and the month-end pack write the same bytes.
 * Every row goes through put(), so no export writes a cell a spreadsheet would run (ADR-152 decision 8).
 */
final class Csv
{
    /** @param  iterable<list<scalar|null>>  $rows */
    public static function toString(array $header, iterable $rows, bool $bom = false): string
    {
        $out = fopen('php://temp', 'r+');
        if ($bom) {
            // Excel reads a BOM-less file as ANSI, which garbles the masking dots and non-Latin names.
            fwrite($out, "\xEF\xBB\xBF");
        }
        self::put($out, $header);
        foreach ($rows as $row) {
            self::put($out, $row);
        }
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    /** The same document in a file of its own, for a list with a row per order. The caller deletes it. */
    public static function toFile(array $header, iterable $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'csv-');
        $out = fopen($path, 'w');
        try {
            self::put($out, $header);
            foreach ($rows as $row) {
                self::put($out, $row);
            }
        } catch (Throwable $e) {
            unlink($path);
            throw $e;
        } finally {
            fclose($out);
        }

        return $path;
    }

    /**
     * One row to an open stream (a streamed download writes row by row).
     *
     * @param  resource  $handle
     * @param  list<scalar|null>  $row
     */
    public static function put($handle, array $row): void
    {
        fputcsv($handle, array_map(self::cell(...), $row), escape: '');
    }

    /** Sen as ringgit with two decimals; blank for a missing figure. */
    public static function rm(?int $sen): string
    {
        return $sen === null ? '' : number_format($sen / 100, 2, '.', '');
    }

    /** OWASP CSV injection: a text cell starting = + - @ tab or CR gets a leading quote; numbers (-5.00, +6012…) stay numbers. */
    private static function cell(mixed $value): mixed
    {
        if (is_string($value) && $value !== '' && ! is_numeric($value) && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }
}
