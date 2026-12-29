<?php

namespace Tests\Feature\Clip;

use App\Models\AdminUser;
use App\Models\BudgetEnvelope;
use App\Models\PlatformSettings;
use App\Services\Accounting\AccountingEvidenceService;
use App\Services\Accounting\MonthCloseService;
use App\Services\Accounting\MonthEndPackBuilder;
use App\Services\Accounting\MonthlyAccountingSummaryService;
use App\Services\Accounting\TransactionRegisterService;
use App\Services\Clipper\ClipperPayoutService;
use App\Services\Withdrawal\WithdrawalPayoutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Lottery;
use Tests\Concerns\ProvesBankStatements;
use Tests\Support\ClipPayoutFixtures;
use Tests\TestCase;

/**
 * ADR-148 decisions 36, 41, T8, T9, T11, S17–S20, W9: PekanClip in the books over three months.
 * - Nov: X and Y earn 6,000 each. Accrued 12,000, paid 0, payable 12,000.
 * - Dec: the 1 Dec ticket (12,000) shrinks to 6,000 at approval after Y is rejected on the 2nd
 *   (−6,000); paid on the 3rd; Z earns 2,000 on the 10th. Accrued −4,000, paid 6,000, payable 2,000.
 * - Jan: X is rejected (−6,000) after it was paid. Accrued −6,000, payable −4,000 (owed by the clipper).
 */
class ClipAccountingTest extends TestCase
{
    use ClipPayoutFixtures;
    use ProvesBankStatements;
    use RefreshDatabase;

    private MonthlyAccountingSummaryService $summary;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.accounting_disk'));
        $this->proveBankStatements(2026, 12);
        $this->setUpClipPayouts();
        PlatformSettings::current()->update(['clip_payout_envelope_id' => BudgetEnvelope::query()->firstOrCreate(['name' => 'Marketing Budget'])->id]);
        $this->summary = app(MonthlyAccountingSummaryService::class);
    }

    protected function tearDown(): void
    {
        Lottery::determineResultNormally();
        parent::tearDown();
    }

    /** @return array{0: int, 1: int, 2: int} accrued, paid, payable */
    private function clipLines(int $year, int $month): array
    {
        $l = $this->summary->forPeriod($year, $month);

        return [$l['clip_fees_accrued_sen'], $l['clip_fees_paid_sen'], $l['clip_fees_payable_sen']];
    }

    private function threeMonths(): void
    {
        $x = $this->earningClip(6_000);
        $y = $this->earningClip(6_000);

        $this->at('2026-11-30 16:10:00');
        $ticket = app(ClipperPayoutService::class)->openMonthly($this->clipper->refresh());
        $this->at('2026-12-02 01:00:00');
        $this->reject($y);
        $admin = AdminUser::factory()->superAdmin()->create();
        app(WithdrawalPayoutService::class)->approve($ticket, $admin);
        $this->at('2026-12-03 02:00:00');
        app(WithdrawalPayoutService::class)->recordPayout($ticket->refresh(), $admin, '2026-12-03', 'MBB-1', UploadedFile::fake()->image('t.png'));
        $this->at('2026-12-10 02:00:00');
        $this->earningClip(2_000);

        $this->at('2027-01-05 02:00:00');
        $this->reject($x);
    }

    public function test_the_clip_lines_roll_forward_over_three_months(): void
    {
        $this->threeMonths();

        $this->assertSame([12_000, 0, 12_000], $this->clipLines(2026, 11));
        $this->assertSame([-4_000, 6_000, 2_000], $this->clipLines(2026, 12));
        $this->assertSame([-6_000, 0, -4_000], $this->clipLines(2027, 1));
    }

    public function test_a_payout_is_counted_once_and_its_proof_is_the_withdrawals(): void
    {
        $this->threeMonths();

        // T8: not also an Envelope Advertising expense of the month.
        $this->assertSame([], $this->summary->envelopeExpensesByCategory(2026, 12));
        $this->assertSame(0, $this->summary->forPeriod(2026, 12)['envelope_manual_expenses_sen']);
        // S18: the posting asks for no proof of its own; the withdrawal has one.
        $this->assertSame([], app(AccountingEvidenceService::class)->gapsFor(2026, 12));
        // T11: the Register names the clipper.
        $rows = collect(app(TransactionRegisterService::class)->rows(Carbon::parse('2026-11-30 16:00:00'), Carbon::parse('2026-12-31 16:00:00')))->where('type', 'withdrawal_payout');
        $this->assertStringContainsString('PekanClip clipper Aina', $rows->sole()['description']);
        $this->assertSame(-6_000, $rows->sole()['net_sen']);
    }

    public function test_month_close_net_includes_the_clip_accrual(): void
    {
        $this->threeMonths();
        $this->at('2027-01-05 03:00:00');

        $preview = app(MonthCloseService::class)->preview(2026, 12);

        $this->assertSame(-4_000, $preview['clip_fees_accrued_sen']);
        $this->assertSame(-4_000, $preview['expenses_after_profit_sen']);
        $this->assertSame($preview['operating_profit_sen'] + 4_000, $preview['net_sen']);
    }

    public function test_the_roll_forward_check_catches_a_payout_without_its_posting(): void
    {
        $this->threeMonths();
        $check = fn () => (fn (int $y, int $m, array $l) => $this->clipRollForward($y, $m, $l))
            ->call(app(MonthEndPackBuilder::class), 2026, 12, $this->summary->forPeriod(2026, 12));

        $this->assertSame([], $check());

        DB::table('budget_envelope_entries')->delete();
        DB::table('budget_envelope_postings')->delete();

        $this->assertSame([['what' => 'PekanClip payable roll-forward (opening + accrued − paid)', 'frozen' => 8_000, 'recomputed' => 2_000]], $check());
    }
}
