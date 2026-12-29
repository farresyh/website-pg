<?php

namespace Tests\Concurrency;

use App\Models\AdminUser;
use App\Models\BudgetEnvelope;
use App\Models\BudgetEnvelopePosting;
use App\Models\Supplier;
use App\Models\SupplierTransfer;
use App\Services\Accounting\AccountingPeriod;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FreshMigratedDatabase;
use Tests\TestCase;

/**
 * ADR-083 2026-12-29 addendum, decision 3: a write dated in a month another
 * process is closing waits for that close, then is refused. Before the period
 * lock it passed its check, waited on the envelopes and landed in the closed
 * month.
 *
 * Requires: docker compose up -d (backend/docker-compose.yml)
 * Run with: php artisan test -c phpunit.concurrency.xml
 */
class ClosedMonthWriteConcurrencyTest extends TestCase
{
    // Not RefreshDatabase — see LedgerWithdrawConcurrencyTest for why.
    use FreshMigratedDatabase;

    private const ENV = [
        'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306',
        'DB_DATABASE' => 'kerox', 'DB_USERNAME' => 'kerox', 'DB_PASSWORD' => 'kerox', 'QUEUE_CONNECTION' => 'sync',
    ];

    /** @return array<string, array{0: string, 1: string}> a write, and the table it must leave empty */
    public static function writes(): array
    {
        return [
            'an envelope posting' => ['app(App\Services\Accounting\BudgetEnvelopeService::class)->post(App\Services\Accounting\EnvelopePostingType::Expense, [["budget_envelope_id" => %ENVELOPE%, "amount_sen" => -5000]], "2026-09-30", "late", %ADMIN%, expenseCategory: App\Services\Accounting\ExpenseCategory::Software);', 'budget_envelope_postings'],
            'a supplier transfer' => ['app(App\Services\Accounting\SupplierFundingService::class)->recordTransfer(App\Models\Supplier::findOrFail(%SUPPLIER%), "2026-09-30", "wise", 10000, 0, "MYR", "100", null, "LATE", null, %ADMIN%);', 'supplier_transfers'],
            'a campaign fee' => ['app(App\Services\Campaign\CampaignFeeSchedule::class)->createCampaign("Late", 10000, "2026-09-01", null, %ADMIN%);', 'campaigns'],
        ];
    }

    #[DataProvider('writes')]
    public function test_a_write_that_waited_for_the_close_is_refused(string $code, string $table): void
    {
        [$run, $rows] = $this->raceAgainstClose($code, $table, commit: true);

        $this->assertStringContainsString('September 2026 is closed', $run->output().$run->errorOutput());
        $this->assertSame(0, $rows);
    }

    #[DataProvider('writes')]
    public function test_a_write_goes_in_when_the_close_it_waited_for_fails(string $code, string $table): void
    {
        [$run, $rows] = $this->raceAgainstClose($code, $table, commit: false);

        $this->assertStringContainsString('WROTE', $run->output(), $run->errorOutput());
        $this->assertSame(1, $rows);
    }

    /** Decision 15: a close with a long history can hold the month longer than MySQL lets a write wait. */
    public function test_a_write_that_waits_too_long_says_a_month_is_being_closed(): void
    {
        $supplier = Supplier::query()->create(['name' => 'Race supplier', 'slug' => 'race-supplier', 'currency' => 'MYR', 'api_config' => [], 'is_active' => true]);
        $admin = AdminUser::factory()->superAdmin()->create();

        DB::beginTransaction();
        AccountingPeriod::lockForClose();
        $run = Process::path(base_path())->env(self::ENV)->timeout(60)->run([PHP_BINARY, 'artisan', 'tinker', '--execute', "DB::statement('SET innodb_lock_wait_timeout = 1'); try { app(App\\Services\\Accounting\\SupplierFundingService::class)->recordTransfer(App\\Models\\Supplier::findOrFail({$supplier->id}), '2026-09-30', 'wise', 10000, 0, 'MYR', '100', null, 'LATE', null, {$admin->id}); } catch (Illuminate\\Validation\\ValidationException \$e) { echo \$e->getMessage(); }"]);
        DB::rollBack();

        $this->assertStringContainsString('A month is being closed right now', $run->output().$run->errorOutput());
        $this->assertSame(0, SupplierTransfer::query()->count());
    }

    /** @return array{0: ProcessResult, 1: int} */
    private function raceAgainstClose(string $code, string $table, bool $commit): array
    {
        $this->primaryAffiliate();
        $admin = AdminUser::factory()->superAdmin()->create();
        $envelope = BudgetEnvelope::query()->firstOrCreate(['name' => 'Capital Rolling'], ['is_active' => true]);
        $supplier = Supplier::query()->create(['name' => 'Race supplier', 'slug' => 'race-supplier', 'currency' => 'MYR', 'api_config' => [], 'is_active' => true]);
        $before = DB::table($table)->count();
        $code = strtr($code, ['%ENVELOPE%' => $envelope->id, '%ADMIN%' => $admin->id, '%SUPPLIER%' => $supplier->id]);

        DB::beginTransaction();
        AccountingPeriod::lockForClose();
        BudgetEnvelope::query()->lockForUpdate()->get();
        // The snapshot trap: the writer's own first read happens before this close commits.
        $run = Process::path(base_path())->env(self::ENV)->timeout(60)->start([PHP_BINARY, 'artisan', 'tinker', '--execute', "DB::transaction(function () { App\\Models\\AccountingPeriodClose::query()->count(); try { {$code} echo 'WROTE'; } catch (Illuminate\\Validation\\ValidationException \$e) { echo \$e->getMessage(); } });"]);
        usleep(4_000_000);
        $this->assertTrue($run->running(), 'The write did not wait for the close: '.$run->output().$run->errorOutput());

        DB::table('accounting_period_closes')->insert([
            'period_month' => '2026-09-01', 'operating_profit_sen' => 0, 'prior_adjustment_sen' => 0, 'allocated_sen' => 0, 'profit_lines' => '{}',
            'cash_balances' => '[]', 'equation' => '{}', 'gap_sen' => 0, 'closed_by' => $admin->id, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
        ]);
        $commit ? DB::commit() : DB::rollBack();

        return [$run->wait(), DB::table($table)->count() - $before];
    }

    public function test_a_close_waits_for_a_write_already_under_way(): void
    {
        $admin = AdminUser::factory()->superAdmin()->create();
        DB::beginTransaction();
        AccountingPeriod::assertOpen('2026-09-30', 'date');
        $run = Process::path(base_path())->env(self::ENV)->timeout(60)->start([PHP_BINARY, 'artisan', 'tinker', '--execute', 'DB::transaction(function () { App\Services\Accounting\AccountingPeriod::lockForClose(); echo "CLOSED"; });']);
        usleep(4_000_000);
        $this->assertTrue($run->running(), $run->output());
        DB::commit();
        $this->assertStringContainsString('CLOSED', $run->wait()->output());
        $this->assertSame(0, BudgetEnvelopePosting::query()->count() + SupplierTransfer::query()->count());
        $this->assertNotNull($admin->id);
    }
}
