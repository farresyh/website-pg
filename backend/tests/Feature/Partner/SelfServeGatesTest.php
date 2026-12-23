<?php

namespace Tests\Feature\Partner;

use App\Models\AdminUser;
use App\Models\PlatformSettings;
use App\Models\Reseller;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Services\PartnerApplication\PartnerApplicationStatus as Status;
use App\Services\Reseller\ResellerAccountStatus;
use App\Services\Reseller\ResellerApiKeyService;
use App\Services\Reseller\ResellerDeactivationReason;
use App\Services\Reseller\ResellerDormancyService;
use App\Services\Reseller\WalletTopupAttemptStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\Support\SelfServeFixtures;
use Tests\TestCase;

/**
 * ADR-133 2026-12-23 addendum, decisions 9–11: API keys wait for the documents review, an unpaid
 * self-serve account is "onboarding", the dormancy line for an account never paid, and the 30-day
 * close of an unpaid self-serve account.
 */
class SelfServeGatesTest extends TestCase
{
    use RefreshDatabase;
    use SelfServeFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSelfServe();
    }

    /** A self-serve account that pressed Pay and never paid (its attempt expired). */
    private function unpaidAccount(): Reseller
    {
        $attempt = $this->pay($this->readyApplication(), $this->tierS);
        $attempt->update(['status' => WalletTopupAttemptStatus::Expired->value]);

        return Reseller::query()->findOrFail($attempt->reseller_id);
    }

    private function paidAccount(): Reseller
    {
        $attempt = $this->pay($this->readyApplication(email: 'paid@example.test'), $this->tierS);
        $this->paid($attempt);

        return Reseller::query()->findOrFail($attempt->reseller_id);
    }

    private function admin(): AdminUser
    {
        return AdminUser::factory()->superAdmin()->create();
    }

    public function test_a_self_serve_reseller_gets_no_api_key_until_its_documents_are_reviewed(): void
    {
        $reseller = $this->paidAccount();
        $keys = app(ResellerApiKeyService::class);

        try {
            $keys->issue($reseller, 'Bot');
            $this->fail('a key was issued before the documents review');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('documents', $e->errors()['name'][0]);
        }

        $application = $reseller->partnerApplication;
        $this->actingAs($this->admin(), 'sanctum')
            ->postJson("/api/partner-applications/{$application->id}/documents-reviewed")
            ->assertOk()
            ->assertJsonPath('documents_reviewed_at', fn ($at) => $at !== null);

        $this->assertNotNull($keys->issue($reseller->fresh(), 'Bot')['plainText']);
    }

    public function test_a_reseller_from_outside_self_serve_is_not_gated(): void
    {
        $reseller = Reseller::query()->create(['business_name' => 'Acme', 'reseller_tier_id' => $this->tierS->id, 'is_active' => true]);

        $this->assertNotNull(app(ResellerApiKeyService::class)->issue($reseller, 'Bot')['plainText']);
    }

    public function test_documents_reviewed_is_refused_for_an_application_from_the_old_flow(): void
    {
        $application = $this->readyApplication(selfServe: false);

        $this->actingAs($this->admin(), 'sanctum')
            ->postJson("/api/partner-applications/{$application->id}/documents-reviewed")
            ->assertUnprocessable();
    }

    public function test_an_unpaid_self_serve_account_is_onboarding_and_hidden_from_counts_until_paid(): void
    {
        $unpaid = $this->unpaidAccount();
        $this->assertSame([$unpaid->id], Reseller::query()->onboarding()->pluck('id')->all());
        $this->assertSame([], Reseller::query()->notOnboarding()->pluck('id')->all());

        $row = collect($this->actingAs($this->admin(), 'sanctum')->getJson('/api/resellers')->assertOk()->json('resellers'))
            ->firstWhere('id', $unpaid->id);
        $this->assertTrue($row['onboarding']);

        $paid = $this->paidAccount();
        $this->assertSame([$paid->id], Reseller::query()->notOnboarding()->pluck('id')->all());
    }

    public function test_the_dormancy_warning_says_the_first_payment_was_never_made(): void
    {
        PlatformSettings::current()->update([
            'reseller_dormancy_enabled' => true, 'reseller_dormancy_enabled_at' => now()->subDays(30),
            'reseller_dormancy_days' => 7, 'reseller_dormancy_warning_days' => 3,
        ]);
        $unpaid = $this->unpaidAccount();

        $this->travel(4)->days();
        $warned = app(ResellerDormancyService::class)->run()['warned'];

        $this->assertSame([$unpaid->id], array_map(fn (Reseller $r) => $r->id, $warned));
        $this->assertTrue($this->emailed("your first payment hasn't been made yet"));
    }

    public function test_an_unpaid_self_serve_account_deactivated_for_30_days_is_closed_and_frees_its_email(): void
    {
        $unpaid = $this->unpaidAccount();
        $paidThenOff = $this->paidAccount();
        $other = Reseller::query()->create(['business_name' => 'Acme', 'reseller_tier_id' => $this->tierS->id, 'is_active' => true]);
        foreach ([$unpaid, $paidThenOff, $other] as $r) {
            app(ResellerAccountStatus::class)->deactivate($r, ResellerDeactivationReason::Dormant, null);
        }

        $this->travel(29)->days();
        $this->artisan('app:close-unpaid-self-serve-resellers')->assertSuccessful();
        $this->assertNotNull(Reseller::query()->find($unpaid->id), 'not before 30 days');

        $this->travel(1)->days();
        $this->artisan('app:close-unpaid-self-serve-resellers')->assertSuccessful();

        $this->assertSoftDeleted($unpaid);
        $this->assertNotSoftDeleted($paidThenOff);
        $this->assertNotSoftDeleted($other);
        $application = $unpaid->partnerApplication()->first();
        $this->assertSame(Status::Declined, $application->status);
        $this->assertNull($application->active_email);
        $this->assertNull($application->password);
        $this->assertSame(0, app(LedgerService::class)->balance(LedgerOwnerType::ResellerWallet, $unpaid->id));
    }

    private function emailed(string $needle): bool
    {
        return collect(Http::recorded())
            ->contains(fn (array $pair) => stripos(html_entity_decode((string) ($pair[0]['html'] ?? ''), ENT_QUOTES), $needle) !== false);
    }
}
