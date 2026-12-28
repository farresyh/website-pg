<?php

namespace Tests\Feature\Reseller;

use App\Models\AdminUser;
use App\Models\Reseller;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Reseller\ResellerTopupInsights;
use App\Services\Reseller\WalletEntryType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** ADR-073 2026-12-28 addendum: top-up figures read from the ledger. */
class ResellerTopupInsightsTest extends TestCase
{
    use RefreshDatabase;

    private int $reference = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-28 04:00:00');
    }

    private function reseller(string $name, ?string $internal = null): Reseller
    {
        return Reseller::query()->create(['business_name' => $name, 'internal_reason' => $internal]);
    }

    private function entry(Reseller $reseller, WalletEntryType $type, int $sen, float $daysAgo): void
    {
        DB::table('ledger_entries')->insert([
            'owner_type' => LedgerOwnerType::ResellerWallet->value, 'owner_id' => $reseller->id, 'type' => $type->value,
            'amount' => $sen, 'reference_type' => 'test', 'reference_id' => ++$this->reference,
            'created_at' => now()->subHours((int) ($daysAgo * 24)),
        ]);
    }

    private function attempt(Reseller $reseller, string $status, int $daysAgo): void
    {
        DB::table('wallet_topup_attempts')->insert([
            'reseller_id' => $reseller->id, 'reference' => 'WT-'.++$this->reference, 'amount_sen' => 1000, 'total_charged_sen' => 1100,
            'channel_code' => 'fpx', 'gateway' => 'chip', 'status' => $status, 'expires_at' => now(), 'created_at' => now()->subDays($daysAgo),
        ]);
    }

    private function read(Reseller $reseller, int $balance = 0): array
    {
        return app(ResellerTopupInsights::class)->forResellers([$reseller->id => $balance])[$reseller->id];
    }

    public function test_only_top_ups_count_and_only_those_in_the_window(): void
    {
        $r = $this->reseller('A');
        $this->entry($r, WalletEntryType::Topup, 50000, 40);
        $this->entry($r, WalletEntryType::Topup, 10000, 20);
        $this->entry($r, WalletEntryType::Topup, 3000, 2);
        $this->entry($r, WalletEntryType::Refund, 900, 1);
        $this->entry($r, WalletEntryType::Rebate, 700, 1);
        $this->attempt($r, 'failed', 3);
        $this->attempt($r, 'expired', 3);
        $this->attempt($r, 'failed', 50);
        $this->attempt($r, 'pending', 0);
        $this->attempt($r, 'paid', 2);

        $this->assertSame([
            'last_at' => now()->subDays(2)->toIso8601String(), 'last_sen' => 3000,
            'window_sen' => 13000, 'window_count' => 2, 'not_paid_count' => 2, 'days_left' => null,
        ], $this->read($r));
    }

    public function test_an_account_that_never_topped_up_has_no_last_date(): void
    {
        $figures = $this->read($this->reseller('A'));

        $this->assertNull($figures['last_at']);
        $this->assertNull($figures['last_sen']);
        $this->assertSame(0, $figures['window_count']);
    }

    public function test_days_left_follows_net_spending_since_the_first_recent_order(): void
    {
        $r = $this->reseller('A');
        foreach ([10, 8, 6, 4, 2] as $daysAgo) {
            $this->entry($r, WalletEntryType::Debit, -2200, $daysAgo);
        }
        $this->entry($r, WalletEntryType::Refund, 1000, 2);

        // RM100 net over 10 days is RM10 a day.
        $this->assertSame(4, $this->read($r, 4990)['days_left']);
        $this->assertSame(0, $this->read($r, 0)['days_left']);
        $this->assertSame(0, $this->read($r, -500)['days_left']);
    }

    public function test_too_few_orders_or_too_short_a_history_gives_no_days_left(): void
    {
        $few = $this->reseller('Few');
        foreach ([10, 5, 3, 1] as $daysAgo) {
            $this->entry($few, WalletEntryType::Debit, -1000, $daysAgo);
        }
        $new = $this->reseller('New');
        foreach (range(1, 8) as $i) {
            $this->entry($new, WalletEntryType::Debit, -1000, 1.5);
        }
        $quiet = $this->reseller('Quiet');
        foreach (range(1, 8) as $i) {
            $this->entry($quiet, WalletEntryType::Debit, -1000, 20);
        }

        $this->assertNull($this->read($few, 5000)['days_left']);
        $this->assertNull($this->read($new, 5000)['days_left']);
        $this->assertNull($this->read($quiet, 5000)['days_left']);
    }

    public function test_the_summary_counts_closed_accounts_but_not_internal_ones(): void
    {
        $big = $this->reseller('Big');
        $closed = $this->reseller('Closed');
        $internal = $this->reseller('Internal', 'Test account');
        $this->entry($big, WalletEntryType::Topup, 7500, 1);
        $this->entry($closed, WalletEntryType::Topup, 2500, 5);
        $this->entry($internal, WalletEntryType::Topup, 90000, 1);
        $closed->delete();

        $this->assertSame([
            'window_days' => 30, 'total_sen' => 10000, 'count' => 2, 'resellers' => 2,
            'largest' => ['name' => 'Big', 'share_percent' => 75],
        ], app(ResellerTopupInsights::class)->summary());
    }

    public function test_the_admin_list_carries_the_figures(): void
    {
        $r = $this->reseller('A');
        $this->entry($r, WalletEntryType::Topup, 3000, 2);
        Sanctum::actingAs(AdminUser::factory()->superAdmin()->create());

        $this->getJson('/api/resellers')->assertOk()
            ->assertJsonPath('resellers.0.topups.window_sen', 3000)
            ->assertJsonPath('topup_summary.total_sen', 3000);
    }
}
