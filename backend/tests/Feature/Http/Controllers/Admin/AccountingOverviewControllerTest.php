<?php

namespace Tests\Feature\Http\Controllers\Admin;

use App\Models\AdminUser;
use App\Models\BudgetEnvelope;
use App\Models\CashAccount;
use App\Models\Order;
use App\Models\PaymentSettlement;
use App\Models\Voucher;
use App\Services\Accounting\MonthCloseService;
use App\Services\Voucher\MarketingVoucherCost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ProvesBankStatements;
use Tests\TestCase;

/**
 * ADR-083 2026-12-07 addendum: the Accounting Overview reads closed months'
 * stored figures, shows the money position only as of a close, compares a
 * month only with a closed one, and a failed voucher sweep is a warning,
 * not a broken page.
 */
class AccountingOverviewControllerTest extends TestCase
{
    use ProvesBankStatements;
    use RefreshDatabase;

    private AdminUser $admin;

    private BudgetEnvelope $capital;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.accounting_disk'));
        $this->proveBankStatements(2026, 9);
        $this->proveBankStatements(2026, 10);
        $this->proveBankStatements(2026, 11);
        $this->travelTo(Carbon::create(2026, 12, 10, 12, 0, 0, 'Asia/Kuala_Lumpur'));
        $this->admin = AdminUser::factory()->superAdmin()->create();
        $this->capital = BudgetEnvelope::query()->firstOrCreate(['name' => 'Capital Rolling']);
        Sanctum::actingAs($this->admin);
    }

    private function order(int $selling, string $paidAt): void
    {
        Order::factory()->delivered()->create([
            'selling_price' => $selling, 'cost_price' => 0, 'transaction_fee' => 0, 'final_amount' => $selling,
            'paid_at' => $paidAt, 'delivered_at' => $paidAt,
        ]);
    }

    private function close(int $month, int $allocate, int $cash): void
    {
        app(MonthCloseService::class)->close(2026, $month, $allocate === 0 ? [] : [['budget_envelope_id' => $this->capital->id, 'amount_sen' => $allocate]], [$this->statement(CashAccount::query()->value('id'), $cash)], 'test', $this->admin->id);
    }

    /** September–November closed, December open with one order so far. */
    private function history(): void
    {
        $this->order(1000, '2026-09-10 02:00:00');
        $this->order(2000, '2026-10-10 02:00:00');
        $this->order(4000, '2026-11-10 02:00:00');
        $this->order(500, '2026-12-03 02:00:00');
        $this->close(9, 1000, 1000);
        $this->close(10, 2000, 3000);
        $this->close(11, 4000, 7500);
    }

    public function test_regular_admin_is_forbidden(): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'admin']));

        $this->getJson('/api/accounting/overview?year=2026&month=12')->assertForbidden();
    }

    public function test_an_open_month_is_so_far_with_no_comparison_and_money_as_of_the_last_close(): void
    {
        $this->history();

        $response = $this->getJson('/api/accounting/overview?year=2026&month=12')
            ->assertOk()
            ->assertJsonPath('period', '2026-12')
            ->assertJsonPath('is_closed', false)
            ->assertJsonPath('days_elapsed', 10)
            ->assertJsonPath('days_in_month', 31)
            ->assertJsonPath('revenue_sen', 500)
            ->assertJsonPath('operating_profit_sen', 500)
            ->assertJsonPath('previous', null)
            ->assertJsonPath('position.period', '2026-11');

        $trend = $response->json('trend');
        $this->assertSame(['2026-07', '2026-08', '2026-09', '2026-10', '2026-11', '2026-12'], array_column($trend, 'period'));
        $this->assertSame([null, null, 1000, 2000, 4000, 500], array_column($trend, 'operating_profit_sen'));
        $this->assertSame([false, false, true, true, true, false], array_column($trend, 'closed'));

        $position = $response->json('position');
        $this->assertSame($position['holds_sen'] - $position['owes_sen'], $position['gap_sen']);
        $this->assertSame(7500 + array_sum(array_column(array_slice($position['holds'], 1), 'amount_sen')), $position['holds_sen']);
        $this->assertSame('Cash accounts (as entered at the close)', $position['holds'][0]['label']);
    }

    public function test_a_closed_month_compares_with_the_closed_month_before_it(): void
    {
        $this->history();

        $this->getJson('/api/accounting/overview?year=2026&month=11')
            ->assertOk()
            ->assertJsonPath('is_closed', true)
            ->assertJsonPath('days_elapsed', null)
            ->assertJsonPath('operating_profit_sen', 4000)
            ->assertJsonPath('previous.period', '2026-10')
            ->assertJsonPath('previous.revenue_sen', 2000)
            ->assertJsonPath('previous.operating_profit_sen', 2000)
            ->assertJsonPath('close.closed_by', $this->admin->name)
            ->assertJsonPath('envelopes.0.name', 'Capital Rolling')
            ->assertJsonPath('envelopes.0.balance_sen', 7000)
            // November's allocation is dated 30 November.
            ->assertJsonPath('envelopes.0.month_change_sen', 4000);
    }

    public function test_settlement_counts_by_gateway_and_status(): void
    {
        $base = ['gateway' => 'chip', 'date_from' => '2026-11-01', 'date_to' => '2026-11-02', 'matched_gross_sen' => 0, 'matched_fee_sen' => 0, 'matched_net_sen' => 0, 'file_gross_sen' => 0, 'file_fee_sen' => 0, 'file_net_sen' => 0, 'original_filename' => 'f.xlsx'];
        PaymentSettlement::query()->create([...$base, 'status' => 'matched']);
        PaymentSettlement::query()->create([...$base, 'status' => 'matched', 'date_to' => '2026-11-05']);
        PaymentSettlement::query()->create([...$base, 'status' => 'variance']);

        $this->getJson('/api/accounting/overview?year=2026&month=12')
            ->assertOk()
            ->assertJsonPath('settlements.chip.matched', 2)
            ->assertJsonPath('settlements.chip.variance', 1)
            ->assertJsonPath('settlements.chip.unrecorded_payouts', 0)
            ->assertJsonPath('settlements.chip.latest_to', '2026-11-05');
    }

    public function test_an_uncharged_expired_marketing_voucher_is_a_warning_and_the_close_still_refuses(): void
    {
        // Issued before ADR-153: no envelope charge. Expired with value left, so the sweep can't return it.
        $voucher = Voucher::query()->create([
            'source' => Voucher::SOURCE_GIFT, 'affiliate_id' => $this->primaryAffiliate()->id, 'code' => 'VC-LEGACY1',
            'customer_email' => 'buyer@example.com', 'amount' => 4300, 'remaining' => 4300, 'status' => 'active',
            'reason' => 'Room UC', 'created_by' => $this->admin->id, 'expires_at' => '2026-12-05 00:00:00',
        ]);

        $this->getJson('/api/accounting/month-close?year=2026&month=12')
            ->assertOk()
            ->assertJsonPath('warnings.0', fn (string $w) => str_contains($w, $voucher->code));
        $this->getJson('/api/accounting/overview?year=2026&month=12')
            ->assertOk()
            ->assertJsonPath('warnings.0', fn (string $w) => str_contains($w, $voucher->code));

        // December's close still refuses while the voucher is uncharged: its own check, unchanged.
        $this->travelTo(Carbon::create(2027, 1, 2, 9, 0, 0, 'Asia/Kuala_Lumpur'));
        $this->assertStringContainsString($voucher->code, (string) app(MarketingVoucherCost::class)->closeBlocker(2026, 12));
    }
}
