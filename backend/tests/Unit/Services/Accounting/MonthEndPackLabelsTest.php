<?php

namespace Tests\Unit\Services\Accounting;

use App\Services\Accounting\MonthEndPackLabels;
use PHPUnit\Framework\TestCase;

/**
 * Found on prod (September and October 2026 packs, 2026-11-25): MySQL hands a
 * JSON column's keys back shortest first, so the summary printed COGS before
 * revenue. The pack prints figures in the order the admin shows them.
 */
class MonthEndPackLabelsTest extends TestCase
{
    public function test_figures_read_back_in_mysqls_key_order_print_in_the_summary_order(): void
    {
        $asMysqlReturnsThem = ['cogs_sen' => 15186, 'sales_revenue_sen' => 15781, 'operating_profit_sen' => 464, 'membership_revenue_sen' => 1990, 'unlabelled_sen' => 1];

        $this->assertSame(
            ['sales_revenue_sen', 'membership_revenue_sen', 'cogs_sen', 'operating_profit_sen', 'unlabelled_sen'],
            array_keys(MonthEndPackLabels::ordered($asMysqlReturnsThem, MonthEndPackLabels::PROFIT)),
        );
        $this->assertSame(15186, MonthEndPackLabels::ordered($asMysqlReturnsThem, MonthEndPackLabels::PROFIT)['cogs_sen']);
    }

    public function test_claims_print_in_the_cash_equation_order(): void
    {
        $claims = ['orders_undelivered_sen' => 0, 'envelopes_sen' => 31234, 'reseller_wallets_sen' => 34796];

        $this->assertSame(['envelopes_sen', 'reseller_wallets_sen', 'orders_undelivered_sen'], array_keys(MonthEndPackLabels::ordered($claims, MonthEndPackLabels::POSITION)));
    }
}
