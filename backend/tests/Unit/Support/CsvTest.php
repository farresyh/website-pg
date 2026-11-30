<?php

namespace Tests\Unit\Support;

use App\Support\Csv;
use PHPUnit\Framework\TestCase;

/** ADR-152 decision 8: one CSV seam that a spreadsheet cannot execute. */
class CsvTest extends TestCase
{
    public function test_a_text_cell_that_a_spreadsheet_would_run_as_a_formula_is_neutralised(): void
    {
        $csv = Csv::toString(['Name'], [['=HYPERLINK("http://x","y")'], ['+cmd'], ['-2+3'], ['@SUM(A1)'], ["\tTab"], ["\rCr"]]);

        $this->assertSame(
            "Name\n\"'=HYPERLINK(\"\"http://x\"\",\"\"y\"\")\"\n'+cmd\n'-2+3\n'@SUM(A1)\n\"'\tTab\"\n\"'\rCr\"\n",
            $csv,
        );
    }

    public function test_numbers_including_negative_amounts_stay_numbers(): void
    {
        $this->assertSame("A,B,C,D\n-5.00,12,+60123456789,Ali\n", Csv::toString(['A', 'B', 'C', 'D'], [[Csv::rm(-500), 12, '+60123456789', 'Ali']]));
    }

    public function test_a_byte_order_mark_is_written_only_when_asked(): void
    {
        $this->assertStringStartsWith("\xEF\xBB\xBFA\n", Csv::toString(['A'], [], bom: true));
        $this->assertStringStartsWith("A\n", Csv::toString(['A'], []));
    }

    public function test_put_writes_one_guarded_row_to_a_stream(): void
    {
        $out = fopen('php://temp', 'r+');
        Csv::put($out, ['=1+1', 'ok']);
        rewind($out);

        $this->assertSame("'=1+1,ok\n", stream_get_contents($out));
    }
}
