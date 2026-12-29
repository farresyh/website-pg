<?php

namespace Tests\Concurrency;

use App\Models\AdminUser;
use App\Models\BudgetEnvelope;
use App\Models\Supplier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FreshMigratedDatabase;
use Tests\TestCase;

/**
 * ADR-083 2026-12-29 addendum, decisions 5 and 6: the same form sent by two
 * processes at once writes one record and answers both with it; two forms for
 * the same payment write one and ask why about the other.
 *
 * Requires: docker compose up -d (backend/docker-compose.yml)
 * Run with: php artisan test -c phpunit.concurrency.xml
 */
class PaymentRecordConcurrencyTest extends TestCase
{
    // Not RefreshDatabase — see LedgerWithdrawConcurrencyTest for why.
    use FreshMigratedDatabase;

    private const ENV = [
        'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306',
        'DB_DATABASE' => 'kerox', 'DB_USERNAME' => 'kerox', 'DB_PASSWORD' => 'kerox', 'QUEUE_CONNECTION' => 'sync',
    ];

    private const POSTING = '$r = app(App\Services\Accounting\BudgetEnvelopeService::class)->post(App\Services\Accounting\EnvelopePostingType::Expense, [["budget_envelope_id" => %ENVELOPE%, "amount_sen" => -5000]], "2026-09-30", "twice", %ADMIN%, expenseCategory: App\Services\Accounting\ExpenseCategory::Software, idempotencyKey: %KEY%);';

    private const TRANSFER = '$r = app(App\Services\Accounting\SupplierFundingService::class)->recordTransfer(App\Models\Supplier::findOrFail(%SUPPLIER%), "2026-09-30", "wise", 10000, 0, "MYR", "100", null, null, null, %ADMIN%, idempotencyKey: %KEY%);';

    /** @return array<string, array{0: string, 1: string, 2: bool}> */
    public static function races(): array
    {
        return [
            'one posting form, sent twice' => [self::POSTING, 'budget_envelope_postings', true],
            'two posting forms, one payment' => [self::POSTING, 'budget_envelope_postings', false],
            'one transfer form, sent twice' => [self::TRANSFER, 'supplier_transfers', true],
            'two transfer forms, one payment' => [self::TRANSFER, 'supplier_transfers', false],
        ];
    }

    #[DataProvider('races')]
    public function test_one_payment_is_recorded_once(string $code, string $table, bool $sameKey): void
    {
        $this->primaryAffiliate();
        $admin = AdminUser::factory()->superAdmin()->create();
        $envelope = BudgetEnvelope::query()->firstOrCreate(['name' => 'Capital Rolling'], ['is_active' => true]);
        $supplier = Supplier::query()->create(['name' => 'Race supplier', 'slug' => 'race-supplier', 'currency' => 'MYR', 'api_config' => [], 'is_active' => true]);
        $code = strtr($code, ['%ENVELOPE%' => $envelope->id, '%ADMIN%' => $admin->id, '%SUPPLIER%' => $supplier->id]);

        // Both processes queue behind this lock, so they reach the check together.
        DB::beginTransaction();
        DB::table('accounting_period_locks')->lockForUpdate()->get();
        $runs = array_map(fn (int $i) => Process::path(base_path())->env(self::ENV)->timeout(60)->start([PHP_BINARY, 'artisan', 'tinker', '--execute',
            'try { '.str_replace('%KEY%', '"form:'.($sameKey ? 'same' : $i).'"', $code)." echo 'ID='.\$r->id; } catch (Illuminate\\Validation\\ValidationException \$e) { echo 'REFUSED='.implode(',', array_keys(\$e->errors())); }",
        ]), [1, 2]);
        usleep(4_000_000);
        foreach ($runs as $run) {
            $this->assertTrue($run->running(), $run->output().$run->errorOutput());
        }
        DB::commit();
        $output = array_map(fn ($run) => trim($run->wait()->output()), $runs);

        $this->assertSame(1, DB::table($table)->count(), implode(' | ', $output));
        $id = 'ID='.DB::table($table)->value('id');
        sort($output);
        $this->assertSame([$id, $sameKey ? $id : 'REFUSED=duplicate_reason'], $output);
        $this->assertSame($table === 'supplier_transfers' ? 1 : 0, DB::table('supplier_ledger_entries')->count());
    }
}
