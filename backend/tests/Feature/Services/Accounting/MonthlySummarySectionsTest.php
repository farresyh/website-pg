<?php

namespace Tests\Feature\Services\Accounting;

use App\Services\Accounting\MonthlyAccountingSummaryService as Summary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ADR-083 2026-12-07 addendum, decision 5: the Monthly Summary's sections
 * and the operating profit come from the same lists, so a page can never
 * draw a line in one section while the close sums it in another.
 */
class MonthlySummarySectionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_line_is_in_exactly_one_section(): void
    {
        $lines = app(Summary::class)->forPeriod(2026, 11);
        $shown = array_keys(array_filter(
            $lines,
            fn (string $key) => $key === 'payment_processing_gain_loss_sen' || (
                ! in_array($key, ['operating_profit_sen', 'cogs_fallback_order_count'], true)
                // A gateway's share of the payment processing line, information only (ADR-022 2026-12-04 decision 24).
                && ! preg_match('/^payment_processing_gain_loss_\w+_sen$/', $key)
            ),
            ARRAY_FILTER_USE_KEY,
        ));

        $sectioned = array_merge(...array_values(Summary::SECTIONS));
        $this->assertSame(count($sectioned), count(array_unique($sectioned)), 'A line is in two sections.');
        $this->assertEqualsCanonicalizing($shown, $sectioned);
    }

    public function test_profit_terms_are_the_profit_section_and_make_the_operating_profit(): void
    {
        $this->assertSame([], array_diff(array_keys(Summary::PROFIT_TERMS), Summary::SECTIONS['profit']));

        foreach (Summary::DETAIL_OF as $detail => $parent) {
            $this->assertArrayHasKey($parent, Summary::PROFIT_TERMS, "{$detail} hangs under a line that is not a profit term.");
            $this->assertArrayNotHasKey($detail, Summary::PROFIT_TERMS);
        }

        $lines = [];
        $expected = 0;
        foreach (Summary::PROFIT_TERMS as $key => $sign) {
            $lines[$key] = $value = random_int(1, 100000);
            $expected += $sign * $value;
        }
        $this->assertSame($expected, Summary::operatingProfit($lines));
    }

    public function test_revenue_is_sales_plus_membership(): void
    {
        $this->assertSame(1500, Summary::revenueSen(['sales_revenue_sen' => 1000, 'membership_revenue_sen' => 500]));
    }
}
