<?php

namespace Tests\Feature\Services\Accounting;

use App\Jobs\BuildMonthEndPackJob;
use App\Models\AccountingEvidence;
use App\Models\AccountingPeriodClose;
use App\Models\AdminUser;
use App\Models\Affiliate;
use App\Models\BudgetEnvelope;
use App\Models\BudgetEnvelopePosting;
use App\Models\CashAccount;
use App\Models\MonthEndPack;
use App\Models\Order;
use App\Services\Accounting\AccountingEvidenceService;
use App\Services\Accounting\AccountingLine;
use App\Services\Accounting\BudgetEnvelopeService;
use App\Services\Accounting\EnvelopePostingType;
use App\Services\Accounting\EvidenceSubject;
use App\Services\Accounting\ExpenseCategory;
use App\Services\Accounting\FundType;
use App\Services\Accounting\MonthCloseService;
use App\Services\Accounting\MonthEndPackService;
use App\Services\Accounting\PaidFrom;
use App\Services\Backup\BackupFailureAlerter;
use App\Services\Campaign\CampaignFeeSchedule;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Services\Order\PaymentStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Mockery;
use RuntimeException;
use Tests\Concerns\ProvesBankStatements;
use Tests\Concerns\ReadsPdfText;
use Tests\TestCase;
use ZipArchive;

/**
 * ADR-083 2026-11-25 addendum, decisions 1–4: the closed month's pack for
 * the outside accountant, built after the close commits, every listing
 * adding up to the figure it explains, every proof file in it or flagged.
 */
class MonthEndPackTest extends TestCase
{
    use ProvesBankStatements;
    use ReadsPdfText;
    use RefreshDatabase;

    private AdminUser $admin;

    private BudgetEnvelope $capital;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.accounting_disk'));
        Storage::fake(config('filesystems.wallet_receipts_disk'));
        $this->proveBankStatements(2026, 9);
        Carbon::setTestNow('2026-10-05 10:00:00');
        $this->admin = AdminUser::factory()->create();
        $this->capital = BudgetEnvelope::query()->firstOrCreate(['name' => 'Capital Rolling']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function receipt(): UploadedFile
    {
        return UploadedFile::fake()->create('receipt.pdf', 10, 'application/pdf');
    }

    /** A September with a loan, an expense, a delivered order and one still owed to its customer. */
    private function september(): void
    {
        $envelopes = new BudgetEnvelopeService;
        $envelopes->post(EnvelopePostingType::Funding, [['budget_envelope_id' => $this->capital->id, 'amount_sen' => 100000]], '2026-09-15', 'loan', $this->admin->id, counterparty: PaidFrom::Lokman, fundType: FundType::Loan, receipt: $this->receipt());
        $envelopes->post(EnvelopePostingType::Expense, [['budget_envelope_id' => $this->capital->id, 'amount_sen' => -500]], '2026-09-20', 'hosting', $this->admin->id, expenseCategory: ExpenseCategory::Software, receipt: $this->receipt());
        Order::factory()->delivered()->create(['selling_price' => 1500, 'cost_price' => 0, 'transaction_fee' => 0, 'final_amount' => 1500, 'paid_at' => '2026-09-10 02:00:00', 'delivered_at' => '2026-09-10 02:00:00']);
        Order::factory()->create(['order_number' => 'PG-OWED', 'selling_price' => 2000, 'cost_price' => 0, 'transaction_fee' => 0, 'final_amount' => 2000, 'payment_status' => PaymentStatus::Paid, 'paid_at' => '2026-09-25 02:00:00']);
    }

    private function closeSeptember(): AccountingPeriodClose
    {
        return app(MonthCloseService::class)->close(2026, 9, [['budget_envelope_id' => $this->capital->id, 'amount_sen' => 1500]],
            [$this->statement(CashAccount::query()->value('id'), 99500)], 'test', $this->admin->id);
    }

    /** @return array<string, string> file name => contents */
    private function unzip(MonthEndPack $pack): array
    {
        $local = tempnam(sys_get_temp_dir(), 'pack-test-');
        file_put_contents($local, Storage::disk(config('filesystems.accounting_disk'))->get($pack->path));
        $zip = new ZipArchive;
        $zip->open($local);
        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $files[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }
        $zip->close();
        unlink($local);

        return $files;
    }

    private static function csvTotal(string $csv): int
    {
        $rows = array_slice(array_map('str_getcsv', array_filter(explode("\n", $csv))), 1);

        return (int) round(array_sum(array_map(fn ($r) => (float) $r[2], $rows)) * 100);
    }

    public function test_a_close_builds_version_one_and_every_listing_adds_up_to_its_figure(): void
    {
        $this->september();
        $close = $this->closeSeptember();

        $pack = MonthEndPack::query()->sole();
        $this->assertSame([1, MonthEndPack::READY], [$pack->version, $pack->status]);
        $this->assertSame('accounting/month-end-packs/2026/09/month-end-pack-2026-09-v1.zip', $pack->path);

        $files = $this->unzip($pack);
        foreach (['00-for-the-accountant/00-README-2026-09.pdf', '00-for-the-accountant/journal-2026-09.csv', '00-for-the-accountant/trial-balance-2026-09.csv', '00-for-the-accountant/profit-and-loss-2026-09.pdf', '00-for-the-accountant/balance-sheet-2026-09.pdf', '00-for-the-accountant/cash-flow-2026-09.pdf', '00-for-the-accountant/bank-reconciliation-2026-09.pdf', '01-summary-2026-09.pdf', '02-transaction-register-2026-09.csv', '03-envelope-ledger-2026-09.csv', '06-chip/payouts-2026-09.csv', '07-supplier-balances-2026-09.csv', '08-director-accounts-2026-09.csv', '10-proofs/index.csv', 'CHECKLIST.txt', 'INDEX.csv'] as $name) {
            $this->assertArrayHasKey($name, $files, "{$name} is in the pack");
        }
        foreach (['assets', 'claims'] as $side) {
            foreach ($close->equation[$side] as $key => $total) {
                $this->assertSame($total, self::csvTotal($files["04-month-end-balances/{$key}.csv"]), "{$key} listing adds up to its figure");
            }
        }
        $this->assertStringContainsString('PG-OWED', $files['04-month-end-balances/orders_undelivered_sen.csv']);
        $proofFiles = array_values(array_filter(array_keys($files), fn ($n) => str_starts_with($n, '10-proofs/') && str_ends_with($n, '.pdf')));
        $this->assertCount(3, $proofFiles, 'two receipts and the bank statement');
        $this->assertStringEndsWith('/receipt.pdf', $proofFiles[0], 'a proof is named by what it is, not its random storage name');
        $this->assertStringNotContainsString('FILE MISSING', $files['10-proofs/index.csv']);
        $this->assertStringContainsString('Lokman', $files['08-director-accounts-2026-09.csv']);
        // ADR-083 2026-12-09 addendum: the journal's and the trial balance's totals row has debits = credits.
        foreach (['journal', 'trial-balance'] as $csv) {
            $rows = array_map('str_getcsv', array_filter(explode("\n", $files["00-for-the-accountant/{$csv}-2026-09.csv"])));
            $total = end($rows);
            $this->assertSame('Total', $csv === 'journal' ? $total[3] : $total[1]);
            $this->assertSame($total[count($total) - 2], $total[count($total) - 1], "{$csv} balances");
        }
    }

    public function test_a_proof_file_gone_from_storage_is_flagged_not_hidden(): void
    {
        $this->september();
        Bus::fake([BuildMonthEndPackJob::class]);
        $this->closeSeptember();
        $expense = BudgetEnvelopePosting::query()->where('type', 'expense')->sole();
        Storage::disk(config('filesystems.accounting_disk'))->delete($expense->receipt_path);

        $pack = MonthEndPack::query()->sole();
        app(MonthEndPackService::class)->build($pack);

        $this->assertStringContainsString('FILE MISSING: '.$expense->receipt_path, $this->unzip($pack->fresh())['10-proofs/index.csv']);
    }

    /** ADR-083 2026-12-30 addendum: the accountant is asked only for what the month really lacks. */
    public function test_the_checklist_asks_only_for_proof_the_month_lacks(): void
    {
        $this->september();
        Bus::fake([BuildMonthEndPackJob::class]);
        $close = $this->closeSeptember();
        $account = CashAccount::query()->sole();
        $checklist = function () use ($close): string {
            $pack = app(MonthEndPackService::class)->request($close, 'test');
            app(MonthEndPackService::class)->build($pack);

            return $this->unzip($pack->fresh())['CHECKLIST.txt'];
        };
        $statement = "{$account->name}, balance at the end of September 2026";

        // The statement is in the pack: nothing to ask, and no account is named by habit.
        $attached = $checklist();
        $this->assertStringNotContainsString($statement, $attached);
        $this->assertStringNotContainsString('MAE', $attached);
        $this->assertStringNotContainsString('RHB', $attached);
        $this->assertStringNotContainsString('CHIP', $attached, 'no payout this month, so no gateway statement to attach');

        // A file gone from storage is asked for.
        $evidence = AccountingEvidence::query()->where('subject_type', EvidenceSubject::BankStatement)->sole();
        Storage::disk(config('filesystems.accounting_disk'))->delete($evidence->path);
        $this->assertStringContainsString("[ ] Bank statement: {$statement}", $checklist());

        // A written reason is pointed to, not asked for again.
        app(AccountingEvidenceService::class)->add(EvidenceSubject::BankStatement, $evidence->subject_id, null, 'It holds personal transactions.', $this->admin->id);
        $explained = $checklist();
        $this->assertStringNotContainsString("[ ] Bank statement: {$statement}", $explained);
        $this->assertStringContainsString("- Bank statement: {$statement}", $explained);
    }

    /** An affiliate (not an owned brand) that earned in September. */
    private function affiliateEarnedInSeptember(): Affiliate
    {
        $affiliate = Affiliate::query()->forceCreate(['business_name' => 'Acme Store', 'markup_pct' => 6, 'max_markup_pct' => 25, 'status' => 'active']);
        Carbon::setTestNow('2026-09-12 02:00:00');
        app(LedgerService::class)->credit(LedgerOwnerType::Affiliate, $affiliate->id, 1500, 'order_profit', 'order', 4242);
        Carbon::setTestNow('2026-10-05 10:00:00');

        return $affiliate;
    }

    /** ADR-152 decision 7: every affiliate's Commission Statement of the month, and only theirs. */
    public function test_the_pack_carries_each_affiliates_commission_statement(): void
    {
        $this->september();
        $this->affiliateEarnedInSeptember();
        $this->closeSeptember();

        $files = $this->unzip(MonthEndPack::query()->sole());

        $statements = array_values(array_filter(array_keys($files), fn ($n) => str_starts_with($n, '11-affiliate-commission-statements/')));
        $this->assertSame(['11-affiliate-commission-statements/commission-statement-acme-store-2026-09.pdf'], $statements);
        $this->assertStringStartsWith('%PDF', $files[$statements[0]]);
        $this->assertStringContainsString('11-affiliate-commission-statements/', $files['INDEX.csv']);
    }

    /** ADR-083 2026-12-29 addendum, decision 13: one ZIP entry replaces another of the same name, and Windows and macOS ignore case. */
    public function test_partners_with_one_name_each_keep_their_statement(): void
    {
        $this->september();
        $campaigns = array_map(fn (string $name, int $fee) => app(CampaignFeeSchedule::class)->createCampaign($name, $fee, '2026-09', null, $this->admin->id, 0, null), ['Ali & Co', 'ALI co', 'Ali & Co'], [10_100, 10_200, 10_300]);
        $this->closeSeptember();

        $files = $this->unzip(MonthEndPack::query()->sole());

        $index = array_column(array_map('str_getcsv', array_filter(explode("\n", $files['INDEX.csv']))), 1, 0);
        $statements = array_filter($files, fn (string $n) => str_starts_with($n, '09-kol-sales-statements/'), ARRAY_FILTER_USE_KEY);
        $this->assertSame(['statement-ali-co-2026-09.pdf', 'statement-ali-co-2026-09-2.pdf', 'statement-ali-co-2026-09-3.pdf'], array_map('basename', array_keys($statements)));
        foreach (array_keys($statements) as $i => $name) {
            $this->assertContains(['RM 101.00', 'RM 102.00', 'RM 103.00'][$i], self::pdfText($files[$name]));
            $this->assertStringContainsString("(campaign #{$campaigns[$i]->id})", $index[$name]);
        }
        $this->assertCount(count($files), array_unique(array_map('strtolower', array_keys($files))));
    }

    public function test_a_failed_build_leaves_no_file_behind(): void
    {
        $this->september();
        $this->mock(BackupFailureAlerter::class)->shouldReceive('alert')->once();
        View::composer('accounting.month-end-pack-checklist', fn () => throw new RuntimeException('the last file failed'));
        $files = fn () => array_values(array_filter(scandir(sys_get_temp_dir()), fn (string $f) => preg_match('/^(pack-|csv-|month-end)/', $f) === 1));
        $before = $files();

        $this->closeSeptember();

        $this->assertSame(MonthEndPack::FAILED, MonthEndPack::query()->sole()->status);
        $this->assertSame($before, $files());
    }

    /** ADR-152 decision 7: a statement whose closing balance is not the frozen affiliate earnings line is a bug. */
    public function test_version_one_fails_when_a_commission_statement_does_not_match_the_frozen_earnings(): void
    {
        $this->september();
        $affiliate = $this->affiliateEarnedInSeptember();
        Bus::fake([BuildMonthEndPackJob::class]);
        $close = $this->closeSeptember();
        $lines = $close->position_lines;
        $lines['affiliate_earnings_sen'] = [AccountingLine::make('Acme Store', "affiliate:{$affiliate->id}", 1400)];
        AccountingPeriodClose::query()->whereKey($close->id)->update(['position_lines' => json_encode($lines)]);
        $alerter = Mockery::mock(BackupFailureAlerter::class);
        $alerter->shouldReceive('alert')->once()->withArgs(fn ($context, $message) => str_contains($message, 'Commission Statement closing balance, Acme Store'));
        $this->app->instance(BackupFailureAlerter::class, $alerter);

        $pack = MonthEndPack::query()->sole();
        app(MonthEndPackService::class)->build($pack);

        $this->assertSame(MonthEndPack::FAILED, $pack->fresh()->status);
    }

    /** Decision 4: right after a close, a recomputed figure that differs is a bug: no pack, an alert. */
    public function test_version_one_fails_and_alerts_when_a_figure_does_not_recompute(): void
    {
        $this->september();
        Bus::fake([BuildMonthEndPackJob::class]);
        $close = $this->closeSeptember();
        $equation = $close->equation;
        $equation['claims']['orders_undelivered_sen'] += 1;
        AccountingPeriodClose::query()->whereKey($close->id)->update(['equation' => json_encode($equation)]);
        $alerter = Mockery::mock(BackupFailureAlerter::class);
        $alerter->shouldReceive('alert')->once()->withArgs(fn ($context, $message, $area) => $area === 'Month-end pack' && str_contains($message, 'Orders paid, not delivered'));
        $this->app->instance(BackupFailureAlerter::class, $alerter);

        $pack = MonthEndPack::query()->sole();
        app(MonthEndPackService::class)->build($pack);

        $this->assertSame(MonthEndPack::FAILED, $pack->fresh()->status);
        $this->assertNull($pack->fresh()->path);
    }

    /** Decision 4: a close taken before rows were frozen (September, October 2026) prints its differences instead. */
    public function test_a_close_without_frozen_rows_is_built_and_rebuilds_its_listings(): void
    {
        $this->september();
        Bus::fake([BuildMonthEndPackJob::class]);
        $close = $this->closeSeptember();
        AccountingPeriodClose::query()->whereKey($close->id)->update(['position_lines' => null]);

        $pack = app(MonthEndPackService::class)->request($close->fresh(), 'Backfill');
        app(MonthEndPackService::class)->build($pack);

        $this->assertSame(MonthEndPack::READY, $pack->fresh()->status);
        $this->assertStringContainsString('rebuilt when the pack was made', $this->unzip($pack->fresh())['INDEX.csv']);
    }

    public function test_late_proof_on_a_closed_month_makes_the_next_version_and_a_reopen_voids_them(): void
    {
        $this->september();
        Bus::fake([BuildMonthEndPackJob::class]);
        $close = $this->closeSeptember();
        $repayment = (new BudgetEnvelopeService)->post(EnvelopePostingType::Repayment, [['budget_envelope_id' => $this->capital->id, 'amount_sen' => -100]], '2026-10-02', 'repay', $this->admin->id, counterparty: PaidFrom::Lokman);
        $expense = BudgetEnvelopePosting::query()->where('type', 'expense')->sole();

        app(AccountingEvidenceService::class)->add(EvidenceSubject::EnvelopePosting, $expense->id, null, 'Second copy of the hosting invoice, sent late.', $this->admin->id);
        app(AccountingEvidenceService::class)->add(EvidenceSubject::EnvelopePosting, $repayment->id, null, 'October is open, so no new September pack.', $this->admin->id);

        $this->assertSame([1, 2], MonthEndPack::query()->orderBy('version')->pluck('version')->all());
        Bus::assertDispatchedTimes(BuildMonthEndPackJob::class, 2);

        app(MonthCloseService::class)->reopen($close, 'test', $this->admin->id);
        $this->assertSame(0, MonthEndPack::query()->whereNull('voided_at')->count());
    }

    public function test_the_admin_downloads_a_ready_pack_and_rebuilds_one(): void
    {
        $this->september();
        $close = $this->closeSeptember();
        $this->actingAsSteppedUp(AdminUser::factory()->superAdmin()->create());

        $preview = $this->getJson('/api/accounting/month-close?year=2026&month=9')->assertOk()->json('close.pack');
        $this->assertSame([1, 'ready'], [$preview['version'], $preview['status']]);
        $this->get("/api/accounting/month-end-packs/{$preview['id']}/download")->assertOk()->assertDownload('month-end-pack-2026-09-v1.zip');

        $this->postJson("/api/accounting/month-close/{$close->id}/pack")->assertCreated();
        $this->assertSame(2, MonthEndPack::query()->max('version'));
    }

    /** Decision 13: September and October 2026 get theirs once, by hand; a rerun does nothing. */
    public function test_the_backfill_command_queues_a_pack_only_for_closes_without_one(): void
    {
        $this->september();
        Bus::fake([BuildMonthEndPackJob::class]);
        $close = $this->closeSeptember();
        MonthEndPack::query()->delete();

        $this->artisan('app:build-missing-month-end-packs --dry-run')->expectsOutput('Would queue: September 2026')->assertSuccessful();
        $this->assertSame(0, MonthEndPack::query()->count());

        $this->artisan('app:build-missing-month-end-packs')->assertSuccessful();
        $this->artisan('app:build-missing-month-end-packs')->expectsOutput('Every closed month already has a pack.')->assertSuccessful();
        $this->assertSame([$close->id], MonthEndPack::query()->pluck('accounting_period_close_id')->all());
    }
}
