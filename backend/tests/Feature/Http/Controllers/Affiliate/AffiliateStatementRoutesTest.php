<?php

namespace Tests\Feature\Http\Controllers\Affiliate;

use App\Models\AdminUser;
use App\Models\Affiliate;
use App\Models\AffiliateUser;
use App\Models\Withdrawal;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Services\Withdrawal\WithdrawalStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** ADR-152 decision 7: who can download which Commission Statement. */
class AffiliateStatementRoutesTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function affiliate(string $name): Affiliate
    {
        $affiliate = Affiliate::query()->forceCreate(['business_name' => $name, 'markup_pct' => 6, 'max_markup_pct' => 25, 'status' => 'active']);
        Carbon::setTestNow('2026-11-10 02:00:00');
        app(LedgerService::class)->credit(LedgerOwnerType::Affiliate, $affiliate->id, 1500, 'order_profit', 'order', 900 + $affiliate->id);
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00', 'Asia/Kuala_Lumpur'));

        return $affiliate;
    }

    private function tokenFor(Affiliate $affiliate): string
    {
        return AffiliateUser::query()->create([
            'owner_type' => 'affiliate', 'owner_id' => $affiliate->id, 'name' => 'Staff', 'email' => "staff{$affiliate->id}@x.test",
            'password' => Hash::make('secret-password'), 'is_active' => true,
        ])->createToken('affiliate')->plainTextToken;
    }

    public function test_an_affiliate_lists_and_downloads_its_own_statements(): void
    {
        $mine = $this->affiliate('Mine');
        $token = $this->tokenFor($mine);

        $this->withToken($token)->getJson('/api/affiliate/statements')
            ->assertOk()->assertExactJson(['data' => [['month' => '2026-11', 'label' => 'November 2026']]]);
        $this->withToken($token)->get('/api/affiliate/statements/2026-11/pdf')
            ->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'attachment; filename="commission-statement-mine-2026-11.pdf"');
        $csv = $this->withToken($token)->get('/api/affiliate/statements/2026-11/csv')->assertOk();
        $this->assertStringContainsString('15.00', $csv->getContent());
    }

    public function test_an_affiliate_never_gets_another_affiliates_rows(): void
    {
        $mine = $this->affiliate('Mine');
        $this->affiliate('Other');

        $csv = $this->withToken($this->tokenFor($mine))->get('/api/affiliate/statements/2026-11/csv')->assertOk()->getContent();

        $this->assertSame(2, substr_count($csv, "\n")); // header and its one row
    }

    public function test_the_open_month_and_bad_formats_are_not_found(): void
    {
        $token = $this->tokenFor($this->affiliate('Mine'));

        $this->withToken($token)->get('/api/affiliate/statements/2026-12/pdf')->assertNotFound();
        $this->withToken($token)->get('/api/affiliate/statements/2026-11/xlsx')->assertNotFound();
    }

    public function test_a_guest_is_refused(): void
    {
        $this->affiliate('Mine');

        $this->getJson('/api/affiliate/statements/2026-11/pdf')->assertUnauthorized();
    }

    public function test_an_admin_downloads_the_statement_a_ticket_pays(): void
    {
        $affiliate = $this->affiliate('Pajo');
        $ticket = Withdrawal::query()->forceCreate([
            'owner_type' => 'affiliate', 'owner_id' => $affiliate->id, 'payout_period' => '2026-12', 'amount' => 1500,
            'status' => WithdrawalStatus::Pending, 'bank_name' => 'MAYBANK', 'bank_account_no' => '123456789', 'bank_account_holder' => 'Pajo',
        ]);
        $manual = Withdrawal::query()->forceCreate([
            'owner_type' => 'affiliate', 'owner_id' => $affiliate->id, 'amount' => 100, 'status' => WithdrawalStatus::Completed,
            'bank_name' => 'MAYBANK', 'bank_account_no' => '1', 'bank_account_holder' => 'Pajo',
        ]);

        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'admin']));
        $this->get("/api/withdrawals/{$ticket->id}/statement/pdf")
            ->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="commission-statement-pajo-2026-11.pdf"');
        $this->get("/api/withdrawals/{$manual->id}/statement/pdf")->assertNotFound();
    }
}
