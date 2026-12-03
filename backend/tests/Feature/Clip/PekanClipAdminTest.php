<?php

namespace Tests\Feature\Clip;

use App\Models\AdminUser;
use App\Models\BudgetEnvelope;
use App\Models\Withdrawal;
use App\Services\Clipper\ClipperPayoutService;
use App\Services\Clipper\ClipperStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Lottery;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ClipPayoutFixtures;
use Tests\TestCase;

/** ADR-148 W4, W5, W6, W10, T18: the PekanClip panel's endpoints and the payout list. */
class PekanClipAdminTest extends TestCase
{
    use ClipPayoutFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpClipPayouts();
    }

    protected function tearDown(): void
    {
        Lottery::determineResultNormally();
        parent::tearDown();
    }

    private function ticket(): Withdrawal
    {
        $this->earningClip(6_000);
        $this->at('2026-11-30 16:10:00');

        return app(ClipperPayoutService::class)->openMonthly($this->clipper->refresh());
    }

    public function test_clipper_tickets_are_listed_on_their_own_with_the_payout_checks(): void
    {
        $ticket = $this->ticket();
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'admin']));

        $this->getJson('/api/withdrawals')->assertOk()->assertJsonCount(0, 'withdrawals');
        $this->getJson('/api/withdrawals?owner_type=clipper')
            ->assertOk()
            ->assertJsonPath('withdrawals.0.id', $ticket->id)
            ->assertJsonPath('withdrawals.0.owner', ['type' => 'clipper', 'id' => $this->clipper->id, 'name' => 'Aina'])
            ->assertJsonPath('withdrawals.0.first_payout', true)
            // "AINA BINTI ALI" against "Aina binti Ali": the same name once normalised.
            ->assertJsonPath('withdrawals.0.name_mismatch', false)
            ->assertJsonPath('withdrawals.0.sent_sen', 6_000)
            ->assertJsonPath('stats.pending.total', 6_000);
    }

    public function test_a_holder_name_that_differs_from_the_legal_name_is_flagged(): void
    {
        $ticket = $this->ticket();
        $ticket->update(['bank_account_holder' => 'SITI BINTI AHMAD']);
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'admin']));

        $this->getJson('/api/withdrawals?owner_type=clipper')->assertJsonPath('withdrawals.0.name_mismatch', true);
    }

    public function test_the_clippers_list_and_the_payout_worklist(): void
    {
        $this->earningClip(4_000);
        $this->at('2026-11-30 16:10:00');
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'admin']));

        $this->getJson('/api/pekanclip/clippers')
            ->assertOk()
            ->assertJsonPath('data.0.balance_sen', 4_000)
            ->assertJsonPath('data.0.bank_set', true)
            ->assertJsonPath('data.0.clips', 1)
            ->assertJsonMissingPath('data.0.bank_account_no');
        $this->getJson('/api/pekanclip/payout-run')->assertOk()->assertJsonPath('below_min.count', 1);
        $this->getJson('/api/pekanclip/clips')->assertOk()->assertJsonPath('data.0.earned_sen', 4_000);

        // Money and account actions are super admin.
        $this->postJson("/api/pekanclip/clippers/{$this->clipper->id}/suspend", ['reason' => 'x'])->assertForbidden();
        $this->getJson('/api/pekanclip/settings')->assertForbidden();
    }

    public function test_a_super_admin_suspends_and_reactivates_a_clipper(): void
    {
        Sanctum::actingAs(AdminUser::factory()->superAdmin()->create());

        $this->postJson("/api/pekanclip/clippers/{$this->clipper->id}/suspend", ['reason' => 'Bought views'])->assertOk()->assertJsonPath('status', 'suspended');
        $this->assertSame(ClipperStatus::Suspended, $this->clipper->refresh()->status);
        $this->postJson("/api/pekanclip/clippers/{$this->clipper->id}/reactivate")->assertOk()->assertJsonPath('status', 'active');
    }

    public function test_payout_settings_keep_the_tt_fee_below_the_foreign_minimum_and_need_an_active_envelope(): void
    {
        Sanctum::actingAs(AdminUser::factory()->superAdmin()->create());
        $archived = BudgetEnvelope::query()->create(['name' => 'Old', 'is_active' => false]);

        $this->patchJson('/api/pekanclip/settings', ['clip_tt_fee_sen' => 10_000])->assertUnprocessable()->assertJsonValidationErrors('clip_tt_fee_sen');
        $this->patchJson('/api/pekanclip/settings', ['clip_payout_min_foreign_sen' => 1_000])->assertUnprocessable()->assertJsonValidationErrors('clip_tt_fee_sen');
        $this->patchJson('/api/pekanclip/settings', ['clip_payout_envelope_id' => $archived->id])->assertUnprocessable()->assertJsonValidationErrors('clip_payout_envelope_id');

        $marketing = BudgetEnvelope::query()->firstOrCreate(['name' => 'Marketing Budget']);
        $this->patchJson('/api/pekanclip/settings', ['clip_payout_envelope_id' => $marketing->id, 'clip_tt_fee_sen' => 1_600, 'clipper_signups_open' => true])
            ->assertOk()
            ->assertJsonPath('clip_payout_envelope_id', $marketing->id)
            ->assertJsonPath('clip_tt_fee_sen', 1_600)
            ->assertJsonPath('clipper_signups_open', true);
    }
}
