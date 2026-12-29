<?php

namespace Tests\Feature\Services\Accounting;

use App\Models\AccountingPeriodClose;
use App\Services\Accounting\ClosedMonthCheck;
use App\Services\Backup\BackupFailureAlerter;
use Database\Seeders\FinancialScenario\FinancialScenario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

/** ADR-083 2026-12-29 second addendum, decision 4: a change to anything a close stands on is noticed and named, and ordinary trade is not. */
class ClosedMonthCheckTest extends TestCase
{
    use RefreshDatabase;

    private FinancialScenario $s;

    /** @var list<string> */
    private array $emails = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.accounting_disk'));
        $alerter = Mockery::mock(BackupFailureAlerter::class);
        $alerter->shouldReceive('alert')->andReturnUsing(function (string $context, string $message) {
            $this->emails[] = $message;
        });
        $this->app->instance(BackupFailureAlerter::class, $alerter);

        $this->s = FinancialScenario::boot('2026-09-01 09:00');
        $this->s->at('2026-09-01 09:10')->fundCompany(2_000_000);
        $this->s->at('2026-09-01 09:20')->supplierTransfer($this->s->apiSupplier, 300_000);
        $this->trade('2026-09-10', '2026-09-12');
        $this->s->at('2026-09-13 10:00')->topUpWallet(5_000);
        $this->s->at('2026-10-02 10:00')->closeMonth(2026, 9);
    }

    private function trade(string $day, string $settledOn): void
    {
        $this->s->at("{$day} 10:00")->pay($this->s->storefrontOrder($this->s->packages[0]));
        $this->s->at("{$settledOn} 12:00")->settleChip();
    }

    /** @return list<string> the emails this run sent */
    private function check(): array
    {
        $this->emails = [];
        app(ClosedMonthCheck::class)->run();

        return $this->emails;
    }

    public function test_ordinary_trade_after_a_close_says_nothing(): void
    {
        $this->assertSame([], $this->check());

        $this->trade('2026-10-02', '2026-10-05');
        $this->s->topUpWallet(1_000);
        $this->assertSame([], $this->check());

        $this->s->at('2026-11-03 10:00')->closeMonth(2026, 10);
        $this->assertSame([], $this->check());
        $this->assertSame([], $this->check());
    }

    public function test_a_balance_changed_in_an_earlier_closed_month_is_named_once(): void
    {
        $this->trade('2026-10-10', '2026-10-12');
        $this->s->at('2026-11-03 10:00')->closeMonth(2026, 10);
        $this->check();
        $closed = AccountingPeriodClose::query()->orderBy('id')->get(['equation', 'profit_lines', 'cash_balances', 'journal'])->toArray();

        // September's top-up, changed by hand; no profit moves.
        DB::table('ledger_entries')->where('owner_type', 'reseller_wallet')->orderBy('id')->limit(1)->increment('amount', 500);

        $emails = $this->check();
        $this->assertCount(1, $emails);
        $this->assertStringContainsString('October 2026: Reseller wallet balances at the month end moved from', $emails[0]);
        $this->assertStringNotContainsString('profit moved', $emails[0]);
        $this->assertSame([], $this->check());
        $this->assertSame($closed, AccountingPeriodClose::query()->orderBy('id')->get(['equation', 'profit_lines', 'cash_balances', 'journal'])->toArray());
    }

    public function test_a_cost_after_operating_profit_that_changes_is_named(): void
    {
        $envelope = (int) DB::table('budget_envelopes')->where('is_active', true)->value('id');
        // An expense dated in the closed month, put in behind the guard.
        $posting = DB::table('budget_envelope_postings')->insertGetId(['type' => 'expense', 'transaction_date' => '2026-09-20', 'amount_sen' => 700, 'description' => 'by hand', 'expense_category' => 'software', 'created_by' => $this->s->admin->id, 'created_at' => now()]);
        DB::table('budget_envelope_entries')->insert(['budget_envelope_posting_id' => $posting, 'budget_envelope_id' => $envelope, 'amount_sen' => -700, 'created_at' => now()]);

        $emails = $this->check();
        $this->assertCount(1, $emails);
        $this->assertStringContainsString('September 2026: net profit moved from', $emails[0]);
        $this->assertStringContainsString('Envelopes', $emails[0]);
        $this->assertStringNotContainsString('operating profit moved', $emails[0]);
    }

    /** The first run after the release: production's October and November already moved by a sen, and that was reported then. */
    public function test_a_movement_the_old_check_already_reported_is_not_reported_again(): void
    {
        DB::table('orders')->whereNotNull('recognised_at')->orderBy('id')->limit(1)->increment('selling_price', 1);
        $this->check();
        AccountingPeriodClose::query()->update(['live_figures' => null]);

        $this->assertSame([], $this->check());
    }
}
