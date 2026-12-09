<?php

namespace Tests\Feature\Services\Accounting;

use App\Services\Accounting\AccountantStatements;
use App\Services\Accounting\CashPositionService;
use App\Services\Accounting\ChartOfAccounts;
use App\Services\Accounting\CloseJournal;
use App\Services\Accounting\EnvelopePostingType;
use App\Services\Accounting\ExpenseCategory;
use App\Services\Accounting\MonthlyAccountingSummaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ADR-083 2026-12-09 addendum, decision 29: every figure a close stores is
 * either posted by the journal or listed as information only, exactly once.
 * The close guard (decision 28) cannot see a key mapped to the wrong account.
 */
class CloseJournalMapTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_profit_line_is_posted_or_information_only_exactly_once(): void
    {
        $keys = array_unique([
            ...array_keys(app(MonthlyAccountingSummaryService::class)->forPeriod(2026, 9)),
            ...array_merge(...array_values(MonthlyAccountingSummaryService::SECTIONS)),
            ...array_keys(MonthlyAccountingSummaryService::PROFIT_TERMS),
        ]);

        foreach ($keys as $key) {
            $homes = (int) isset(CloseJournal::PROFIT_LINE_ACCOUNTS[$key])
                + (int) in_array($key, CloseJournal::PROFIT_LINES_POSTED_ELSEWHERE, true)
                + (int) in_array($key, CloseJournal::INFORMATION_ONLY, true)
                + (int) (preg_match('/^payment_processing_gain_loss_.+_sen$/', $key) && $key !== 'payment_processing_gain_loss_sen');
            $this->assertSame(1, $homes, "{$key} must be posted or information only, exactly once.");
        }
        foreach ([...array_keys(CloseJournal::PROFIT_LINE_ACCOUNTS), ...CloseJournal::PROFIT_LINES_POSTED_ELSEWHERE, ...CloseJournal::INFORMATION_ONLY] as $mapped) {
            $this->assertContains($mapped, $keys, "{$mapped} is mapped but no close stores it.");
        }
    }

    public function test_every_position_figure_has_an_account(): void
    {
        $position = app(CashPositionService::class)->asOf(2026, 9);

        foreach (array_keys($position['assets']) as $key) {
            $this->assertTrue(isset(CloseJournal::ASSET_ACCOUNTS[$key]) || str_ends_with($key, '_unsettled_net_sen'), "asset {$key}");
        }
        foreach (array_keys($position['claims']) as $key) {
            $this->assertTrue(isset(CloseJournal::CLAIM_ACCOUNTS[$key]) || $key === 'envelopes_sen', "claim {$key}");
        }
        $this->assertSame([], array_diff(array_keys(CloseJournal::CLAIM_ACCOUNTS), array_keys($position['claims'])));
    }

    public function test_every_expense_category_and_posting_type_has_a_rule(): void
    {
        $this->assertEqualsCanonicalizing(array_column(ExpenseCategory::cases(), 'value'), array_keys(CloseJournal::EXPENSE_CATEGORY_ACCOUNTS));
        $this->assertEqualsCanonicalizing(array_column(EnvelopePostingType::cases(), 'value'), array_keys(CloseJournal::POSTING_TYPES));
    }

    public function test_every_account_the_maps_name_exists(): void
    {
        $named = [
            ...array_column(array_merge(...array_values(CloseJournal::PROFIT_LINE_ACCOUNTS)), 0),
            ...array_values(CloseJournal::CLAIM_ACCOUNTS),
            ...array_values(CloseJournal::ASSET_ACCOUNTS),
            ...array_values(CloseJournal::EXPENSE_CATEGORY_ACCOUNTS),
        ];
        foreach ($named as $account) {
            $this->assertArrayHasKey($account, ChartOfAccounts::ACCOUNTS);
        }
    }

    /** Decision 17: every account but Bank has a cash flow line, so the statement adds up to the change in cash. */
    public function test_every_account_but_bank_has_a_cash_flow_line(): void
    {
        $this->assertEqualsCanonicalizing(array_values(array_diff(array_keys(ChartOfAccounts::ACCOUNTS), ['bank'])), array_keys(AccountantStatements::CASH_FLOW));
        foreach (AccountantStatements::CASH_FLOW as $line) {
            $this->assertArrayHasKey($line, AccountantStatements::CASH_FLOW_LINES);
        }
    }
}
