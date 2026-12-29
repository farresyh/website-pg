<?php

namespace Tests\Feature\Services\Accounting;

use App\Models\AccountingPeriodClose;
use Database\Seeders\FinancialScenario\FinancialScenario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** ADR-083 2026-12-29 second addendum, decision 5. */
class FreezeAccountantJournalsTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<list<array<string, mixed>>> what the closes themselves wrote */
    private array $written;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.accounting_disk'));
        $s = FinancialScenario::boot('2026-09-01 09:00');
        $s->at('2026-09-01 09:10')->fundCompany(2_000_000);
        $s->at('2026-09-01 09:20')->supplierTransfer($s->apiSupplier, 300_000);
        foreach ([9 => '2026-10-02', 10 => '2026-11-03', 11 => '2026-12-03'] as $month => $closedOn) {
            $s->at(sprintf('2026-%02d-10 10:00', $month))->pay($s->storefrontOrder($s->packages[0]));
            $s->at(sprintf('2026-%02d-12 12:00', $month))->settleChip();
            $s->at("{$closedOn} 10:00")->closeMonth(2026, $month);
        }
        $this->written = $this->journals();
        // As closed before the journal existed.
        DB::table('accounting_period_closes')->update(['journal' => null]);
    }

    /** @return list<?list<array<string, mixed>>> */
    private function journals(): array
    {
        return AccountingPeriodClose::query()->orderBy('period_month')->get()->pluck('journal')->all();
    }

    private function freeze(bool $write): string
    {
        $this->assertSame(0, Artisan::call('app:freeze-accountant-journals', ['--write' => $write]));

        return Artisan::output();
    }

    public function test_the_dry_run_only_reads_and_the_write_stores_what_the_closes_would_have(): void
    {
        DB::enableQueryLog();
        $dry = $this->freeze(false);
        $writes = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $q) => preg_match('/^\s*(insert|update|delete|replace)/i', $q) === 1);
        $this->assertSame([], array_values($writes));
        $this->assertSame([null, null, null], $this->journals());
        $this->assertStringContainsString('nothing was written', $dry);

        $stored = $this->freeze(true);
        $this->assertSame($this->written, $this->journals());
        // The approval holds for what is stored: the same table, fingerprints included.
        $table = fn (string $output) => array_values(array_filter(explode("\n", $output), fn (string $l) => str_contains($l, ' 2026 ')));
        $this->assertCount(3, $table($dry));
        $this->assertSame($table($dry), $table($stored));

        $this->assertStringContainsString('Nothing was written', $this->freeze(true));
    }

    public function test_one_month_that_fails_a_guard_leaves_every_month_unwritten(): void
    {
        DB::table('accounting_period_closes')->where('period_month', 'like', '2026-10-01%')->update(['gap_sen' => 500]);

        foreach ([false, true] as $write) {
            $this->artisan('app:freeze-accountant-journals', ['--write' => $write])->expectsOutputToContain('Nothing was written.')->assertFailed();
        }
        $this->assertSame([null, null, null], $this->journals());
    }

    public function test_a_journal_already_frozen_is_never_replaced(): void
    {
        $kept = [['account' => 'software', 'ref' => null, 'memo' => 'kept', 'debit_sen' => 1, 'credit_sen' => 0]];
        AccountingPeriodClose::query()->orderByDesc('period_month')->first()->update(['journal' => $kept]);

        $this->freeze(true);

        $this->assertSame([$this->written[0], $this->written[1], $kept], $this->journals());
    }
}
