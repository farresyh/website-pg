<?php

namespace Tests\Feature\Services\Voucher;

use App\Models\AdminUser;
use App\Models\BudgetEnvelope;
use App\Models\BudgetEnvelopePosting;
use App\Models\PlatformSettings;
use App\Models\Voucher;
use App\Services\Accounting\AccountingOverviewService;
use App\Services\Accounting\BudgetEnvelopeService;
use App\Services\Accounting\CashPositionService;
use App\Services\Accounting\EnvelopePostingType;
use App\Services\Accounting\MonthCloseService;
use App\Services\Accounting\MonthlyAccountingSummaryService;
use App\Services\Voucher\InvalidVoucherException;
use App\Services\Voucher\MarketingVoucherCost;
use App\Services\Voucher\VoucherService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * ADR-153 decisions 6, 7, 9, 10 and 13: a marketing voucher's cost sits on
 * its envelope, not in operating profit; the close sweeps and checks; an
 * envelope still owed a return can't be archived; the transition command
 * charges the vouchers issued before ADR-153 once.
 */
class MarketingVoucherAccountingTest extends TestCase
{
    use RefreshDatabase;

    private AdminUser $admin;

    private BudgetEnvelope $marketing;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::create(2026, 12, 10, 12, 0, 0, 'Asia/Kuala_Lumpur'));
        $this->admin = AdminUser::factory()->superAdmin()->create();
        $this->marketing = BudgetEnvelope::query()->firstOrCreate(['name' => 'Marketing Budget']);
        PlatformSettings::current()->update(['marketing_voucher_envelope_id' => $this->marketing->id]);
    }

    private function issue(int $amount = 4300, ?string $expiresAt = '2026-12-20'): Voucher
    {
        return app(VoucherService::class)->issue('buyer@example.com', $amount, 'Room UC', $expiresAt, $this->admin->id, null, $this->primaryAffiliate()->id);
    }

    /** A voucher issued before ADR-153: the ledger debit only, no envelope charge. */
    private function legacyVoucher(int $amount = 4300): Voucher
    {
        return Voucher::query()->create([
            'source' => Voucher::SOURCE_GIFT, 'affiliate_id' => $this->primaryAffiliate()->id, 'code' => 'VC-'.strtoupper(uniqid()),
            'customer_email' => 'buyer@example.com', 'amount' => $amount, 'remaining' => $amount, 'status' => 'active',
            'reason' => 'Room UC - KLUQ', 'created_by' => $this->admin->id,
        ]);
    }

    public function test_a_marketing_voucher_never_moves_operating_profit_and_shows_as_its_envelope_line(): void
    {
        $before = app(MonthlyAccountingSummaryService::class)->forPeriod(2026, 12);

        $this->issue();
        $issued = app(MonthlyAccountingSummaryService::class)->forPeriod(2026, 12);
        $this->assertSame($before['operating_profit_sen'], $issued['operating_profit_sen']);
        $this->assertSame(4300, $issued['marketing_vouchers_envelope_sen']);

        // Expired unspent: back to the envelope, and not breakage in operating profit.
        $this->travelTo(Carbon::create(2026, 12, 21, 9, 0, 0, 'Asia/Kuala_Lumpur'));
        app(MonthCloseService::class)->preview(2026, 12);
        $expired = app(MonthlyAccountingSummaryService::class)->forPeriod(2026, 12);
        $this->assertSame(0, $expired['voucher_breakage_sen']);
        $this->assertSame(0, $expired['marketing_vouchers_envelope_sen']);
        $this->assertSame($before['operating_profit_sen'], $expired['operating_profit_sen']);
        $this->assertSame(0, $this->marketing->balanceSen());

        $details = app(MonthlyAccountingSummaryService::class)->detailLines(2026, 12)['marketing_vouchers_envelope_sen'];
        $this->assertSame(0, array_sum(array_column($details, 'amount_sen')));
        $this->assertCount(2, $details);
    }

    public function test_the_envelope_check_counts_marketing_postings(): void
    {
        $this->issue();
        $position = app(CashPositionService::class)->asOf(2026, 12, 0);

        $this->assertSame($position['claims']['envelopes_sen'], $position['envelope_identity_sen']);
        $this->assertSame(-4300, $position['claims']['envelopes_sen']);
    }

    public function test_the_close_refuses_while_a_marketing_voucher_is_uncharged_and_the_command_charges_it_once(): void
    {
        $legacy = $this->legacyVoucher();
        $this->travelTo(Carbon::create(2027, 1, 2, 9, 0, 0, 'Asia/Kuala_Lumpur'));

        $blocker = fn () => app(MarketingVoucherCost::class)->closeBlocker(2026, 12);
        $this->assertStringContainsString($legacy->code, (string) $blocker());

        $this->artisan('app:charge-marketing-vouchers', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, BudgetEnvelopePosting::query()->count());

        $this->artisan('app:charge-marketing-vouchers')->assertSuccessful();
        $this->artisan('app:charge-marketing-vouchers')->assertSuccessful();

        $charge = BudgetEnvelopePosting::query()->where('voucher_id', $legacy->id)->sole();
        $this->assertSame(-4300, $charge->amount_sen);
        // Dated its own issue day, in December, not the day the command ran.
        $this->assertSame('2026-12-10', $charge->transaction_date->toDateString());
        $this->assertNull($blocker());
    }

    public function test_the_close_returns_expired_vouchers_before_it_checks(): void
    {
        $voucher = $this->issue(expiresAt: '2026-12-31');
        $this->travelTo(Carbon::create(2027, 1, 1, 0, 1, 0, 'Asia/Kuala_Lumpur'));

        // The daily task has not run yet, so the check would block; the preview sweeps first.
        $this->assertStringContainsString($voucher->code, (string) app(MarketingVoucherCost::class)->closeBlocker(2026, 12));
        app(MonthCloseService::class)->preview(2026, 12);

        $this->assertNull(app(MarketingVoucherCost::class)->closeBlocker(2026, 12));
        $this->assertSame('2026-12-31', BudgetEnvelopePosting::query()->where('voucher_id', $voucher->id)->where('amount_sen', '>', 0)->sole()->transaction_date->toDateString());
    }

    /** The Overview and the agents' accounting tool are read-only: the daily task and the month close do the returning. */
    public function test_the_overview_reads_without_returning_an_expired_voucher(): void
    {
        $this->issue(expiresAt: '2026-12-31');
        $this->travelTo(Carbon::create(2027, 1, 1, 0, 1, 0, 'Asia/Kuala_Lumpur'));
        $writes = [];
        DB::listen(function ($q) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete)/i', $q->sql) === 1) {
                $writes[] = $q->sql;
            }
        });

        app(AccountingOverviewService::class)->forMonth(2026, 12);
        $this->assertSame([], $writes);
        app(MonthCloseService::class)->preview(2026, 12);
        $this->assertNotSame([], $writes);
    }

    public function test_an_envelope_with_an_open_marketing_voucher_cannot_be_archived(): void
    {
        $this->issue();
        $other = BudgetEnvelope::query()->create(['name' => 'Ops']);
        app(BudgetEnvelopeService::class)->post(
            EnvelopePostingType::Transfer,
            [['budget_envelope_id' => $other->id, 'amount_sen' => -4300], ['budget_envelope_id' => $this->marketing->id, 'amount_sen' => 4300]],
            '2026-12-10', 'Top up', $this->admin->id,
        );
        $this->assertSame(0, $this->marketing->balanceSen());
        $this->actingAsSteppedUp($this->admin);

        $this->patchJson("/api/accounting/envelopes/{$this->marketing->id}", ['is_active' => false])->assertUnprocessable()->assertJsonValidationErrors('is_active');
    }

    public function test_an_expired_merge_of_vouchers_needs_no_more_than_its_sources_charge(): void
    {
        try {
            app(VoucherService::class)->merge([$this->issue(1000)->id, $this->issue(2000)->id], 'One code', $this->admin->id, null);
            $this->fail('A merged marketing voucher needs an expiry.');
        } catch (InvalidVoucherException) {
        }

        $this->assertSame(-3000, $this->marketing->balanceSen());
    }

    public function test_issue_refuses_without_an_envelope(): void
    {
        PlatformSettings::current()->update(['marketing_voucher_envelope_id' => null]);

        $this->expectException(ValidationException::class);
        $this->issue();
    }
}
