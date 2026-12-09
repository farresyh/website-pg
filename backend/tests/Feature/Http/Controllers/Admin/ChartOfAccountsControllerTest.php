<?php

namespace Tests\Feature\Http\Controllers\Admin;

use App\Models\AccountCodeOverride;
use App\Models\AccountingPeriodClose;
use App\Models\AdminUser;
use App\Models\CashAccount;
use App\Models\PlatformSettings;
use App\Services\Accounting\ChartOfAccounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** ADR-083 2026-12-09 addendum, decisions 5, 8 and 25. */
class ChartOfAccountsControllerTest extends TestCase
{
    use RefreshDatabase;

    private AdminUser $admin;

    private CashAccount $maybank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = AdminUser::factory()->superAdmin()->create();
        $this->maybank = CashAccount::query()->create(['name' => 'Maybank LWF', 'is_active' => true]);
        Sanctum::actingAs($this->admin);
    }

    public function test_regular_admin_is_forbidden(): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'admin']));

        $this->getJson('/api/accounting/chart-of-accounts')->assertForbidden();
        $this->putJson('/api/accounting/chart-of-accounts', [])->assertForbidden();
    }

    public function test_it_lists_every_account_with_its_defaults_and_the_year_end(): void
    {
        $response = $this->getJson('/api/accounting/chart-of-accounts')->assertOk();
        $accounts = collect($response->json('accounts'))->keyBy('key');

        $this->assertSame(12, $response->json('financial_year_end_month'));
        $this->assertSame(['key' => 'sales', 'type' => 'income', 'code' => '4000', 'name' => 'Sales (gross)', 'default_code' => '4000', 'default_name' => 'Sales (gross)'], $accounts['sales']);
        $this->assertSame('1000-'.$this->maybank->id, $accounts["bank.{$this->maybank->id}"]['code']);
        $this->assertSame('Bank – Maybank LWF', $accounts["bank.{$this->maybank->id}"]['name']);
        $this->assertSame('2900-LOK', $accounts['director_loan.lokman']['code']);
        // One Bank per cash account and one loan per director stand in for the two bases.
        $this->assertFalse($accounts->has('bank'));
        $this->assertFalse($accounts->has('director_loan'));
        $this->assertCount(count(ChartOfAccounts::ACCOUNTS) - 2 + CashAccount::query()->count() + 3, $accounts);
    }

    public function test_it_saves_codes_names_and_the_year_end_and_a_default_drops_its_override(): void
    {
        $this->putJson('/api/accounting/chart-of-accounts', [
            'accounts' => [
                ['key' => 'sales', 'code' => ' 500-000 ', 'name' => 'Sales'],
                ['key' => "bank.{$this->maybank->id}", 'code' => '310-001', 'name' => 'Maybank Current'],
            ],
            'financial_year_end_month' => 6,
        ])->assertOk()->assertJsonPath('financial_year_end_month', 6);

        $accounts = collect(app(ChartOfAccounts::class)->accounts())->keyBy('key');
        $this->assertSame(['500-000', 'Sales'], [$accounts['sales']['code'], $accounts['sales']['name']]);
        $this->assertSame('310-001', $accounts["bank.{$this->maybank->id}"]['code']);
        $this->assertSame(6, PlatformSettings::current()->financial_year_end_month);
        $this->assertSame(2, AccountCodeOverride::query()->count());

        $this->putJson('/api/accounting/chart-of-accounts', [
            'accounts' => [['key' => 'sales', 'code' => '4000', 'name' => 'Sales (gross)']],
            'financial_year_end_month' => 12,
        ])->assertOk();
        $this->assertSame(['bank.'.$this->maybank->id], AccountCodeOverride::query()->pluck('account_key')->all());
    }

    public function test_a_code_must_be_unique_across_every_account_ignoring_case(): void
    {
        AccountCodeOverride::query()->create(['account_key' => 'software', 'code' => 'ABC', 'name' => 'Software and tools']);

        // Against another account's default code.
        $this->putJson('/api/accounting/chart-of-accounts', ['accounts' => [['key' => 'sales', 'code' => '6990', 'name' => 'Sales']], 'financial_year_end_month' => 12])
            ->assertUnprocessable()->assertJsonValidationErrors('accounts.0.code');
        // Against another account's saved code, in another case.
        $this->putJson('/api/accounting/chart-of-accounts', ['accounts' => [['key' => 'sales', 'code' => 'abc', 'name' => 'Sales']], 'financial_year_end_month' => 12])
            ->assertUnprocessable()->assertJsonValidationErrors('accounts.0.code');
        // Two changes swapping codes are fine.
        $this->putJson('/api/accounting/chart-of-accounts', ['accounts' => [
            ['key' => 'sales', 'code' => '6990', 'name' => 'Sales (gross)'],
            ['key' => 'reconciliation_difference', 'code' => '4000', 'name' => 'Reconciliation difference'],
        ], 'financial_year_end_month' => 12])->assertOk();
    }

    public function test_it_refuses_a_bad_code_name_key_or_month(): void
    {
        $put = fn (array $account, int $month = 12) => $this->putJson('/api/accounting/chart-of-accounts', ['accounts' => [$account], 'financial_year_end_month' => $month]);

        $put(['key' => 'sales', 'code' => '12345678901', 'name' => 'Sales'])->assertJsonValidationErrors('accounts.0.code');
        $put(['key' => 'sales', 'code' => '   ', 'name' => 'Sales'])->assertJsonValidationErrors('accounts.0.code');
        $put(['key' => 'sales', 'code' => '4000', 'name' => ' '])->assertJsonValidationErrors('accounts.0.name');
        $put(['key' => 'bank', 'code' => '1', 'name' => 'Bank'])->assertJsonValidationErrors('accounts.0.key');
        $put(['key' => 'sales', 'code' => '4000', 'name' => 'Sales'], 13)->assertJsonValidationErrors('financial_year_end_month');
        $this->assertSame(0, AccountCodeOverride::query()->count());
    }

    public function test_renaming_an_account_leaves_a_frozen_journal_unchanged(): void
    {
        $journal = [['account' => 'sales', 'ref' => null, 'memo' => 'Sales (gross)', 'debit_sen' => 0, 'credit_sen' => 12_345]];
        $close = AccountingPeriodClose::query()->create([
            'period_month' => '2026-09-01', 'operating_profit_sen' => 0, 'prior_adjustment_sen' => 0, 'allocated_sen' => 0,
            'profit_lines' => [], 'cash_balances' => [], 'equation' => [], 'gap_sen' => 0, 'closed_by' => $this->admin->id, 'journal' => $journal,
        ]);

        $this->putJson('/api/accounting/chart-of-accounts', ['accounts' => [['key' => 'sales', 'code' => '500-000', 'name' => 'Revenue']], 'financial_year_end_month' => 12])->assertOk();

        $this->assertSame($journal, $close->fresh()->journal);
    }
}
