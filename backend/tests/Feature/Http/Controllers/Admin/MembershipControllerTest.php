<?php

namespace Tests\Feature\Http\Controllers\Admin;

use App\Models\AdminUser;
use App\Models\Affiliate;
use App\Models\Membership;
use App\Models\MembershipCheckoutAttempt;
use App\Models\MembershipPlan;
use App\Models\MembershipReminder;
use App\Services\Membership\MembershipFeeService;
use App\Services\Region\Region;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * ADR-027 continued addendum decision 15 / Phase 6.5 (grilled
 * 2026-08-29): the admin member registry + record-payment endpoints.
 * `super_admin` only, same tier as membership-plans.
 *
 * ADR-061 decision 5 (PR-B): a membership belongs to one brand — every
 * record-payment call names the `affiliate_id`, and the registry can be
 * filtered by it.
 */
class MembershipControllerTest extends TestCase
{
    use RefreshDatabase;

    private Affiliate $brand;

    protected function setUp(): void
    {
        parent::setUp();
        // The primary affiliate is internal + membership-enabled (the
        // helper's defaults), so it is a valid record-payment target.
        $this->brand = $this->primaryAffiliate();
        // ADR-068 decision 9: recordFeePaid() now dispatches the receipt
        // email; fake the queue so a booked payment doesn't reach Resend.
        Queue::fake();
    }

    private function actingAsSuperAdmin(): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));
    }

    private function tier1(): MembershipPlan
    {
        return MembershipPlan::query()->where('name', 'Tier 1')->firstOrFail();
    }

    public function test_index_lists_members_with_effective_status_and_derived_quota(): void
    {
        $this->actingAsSuperAdmin();
        $plan = $this->tier1();

        Membership::query()->create([
            'affiliate_id' => $this->brand->id,
            'email' => 'active@example.com',
            'membership_plan_id' => $plan->id,
            'status' => 'active',
            'cycle_started_at' => now(),
            'quota_remaining_minor' => 4000,
            'expires_at' => now()->addDays(10),
        ]);

        // Lapsed but status not yet flipped by the sweep — must read expired (Q15).
        Membership::query()->create([
            'affiliate_id' => $this->brand->id,
            'email' => 'lapsed@example.com',
            'membership_plan_id' => $plan->id,
            'status' => 'active',
            'cycle_started_at' => now()->subDays(40),
            'quota_remaining_minor' => 0,
            'expires_at' => now()->subDays(2),
        ]);

        $response = $this->getJson('/api/memberships')->assertOk();

        $rows = collect($response->json('data'))->keyBy('email');

        $this->assertSame('active', $rows['active@example.com']['status']);
        $this->assertSame(6000, $rows['active@example.com']['quota_used']['minor']); // 10000 - 4000
        $this->assertSame('expired', $rows['lapsed@example.com']['status']);
        $this->assertSame($plan->name, $rows['active@example.com']['plan_name']);
        $this->assertSame($this->brand->business_name, $rows['active@example.com']['brand_name']);
    }

    /** PR 7-prep B2: a foreign member's quota is shown in the membership's currency, against the plan's price there. */
    public function test_a_foreign_members_quota_is_in_its_own_currency(): void
    {
        $this->actingAsSuperAdmin();
        $plan = $this->tier1();
        $plan->prices()->create(['currency' => 'SGD', 'fee_minor' => 630, 'quota_minor' => 19000]);
        Membership::query()->create([
            'affiliate_id' => $this->brand->id, 'email' => 'sg@example.com', 'membership_plan_id' => $plan->id, 'region' => 'SG',
            'status' => 'active', 'cycle_started_at' => now(), 'quota_remaining_minor' => 15000, 'expires_at' => now()->addDays(10),
        ]);

        $row = collect($this->getJson('/api/memberships')->assertOk()->json('data'))->keyBy('email')['sg@example.com'];

        $this->assertSame(['minor' => 4000, 'currency' => 'SGD', 'display' => 'S$40.00'], $row['quota_used']);
        $this->assertSame('S$190.00', $row['quota_total']['display']);
        $this->assertSame('S$150.00', $row['quota_remaining']['display']);
    }

    public function test_index_can_be_filtered_by_brand(): void
    {
        $this->actingAsSuperAdmin();
        $plan = $this->tier1();
        $otherBrand = Affiliate::query()->create([
            'business_name' => 'Sister Brand',
            'markup_pct' => 0,
            'status' => 'active',
            'is_owned' => true,
            'membership_enabled' => true,
        ]);

        Membership::query()->create([
            'affiliate_id' => $this->brand->id, 'email' => 'a@example.com', 'membership_plan_id' => $plan->id,
            'status' => 'active', 'cycle_started_at' => now(), 'quota_remaining_minor' => 1, 'expires_at' => now()->addDay(),
        ]);
        Membership::query()->create([
            'affiliate_id' => $otherBrand->id, 'email' => 'b@example.com', 'membership_plan_id' => $plan->id,
            'status' => 'active', 'cycle_started_at' => now(), 'quota_remaining_minor' => 1, 'expires_at' => now()->addDay(),
        ]);

        $rows = $this->getJson("/api/memberships?affiliate_id={$otherBrand->id}")->assertOk()->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame('b@example.com', $rows[0]['email']);
    }

    public function test_brands_lists_only_internal_membership_enabled_affiliates(): void
    {
        $this->actingAsSuperAdmin();
        Affiliate::query()->create(['business_name' => 'Third-party', 'markup_pct' => 5, 'status' => 'active', 'is_owned' => false, 'membership_enabled' => false]);
        Affiliate::query()->create(['business_name' => 'Internal, membership off', 'markup_pct' => 0, 'status' => 'active', 'is_owned' => true, 'membership_enabled' => false]);

        $brands = $this->getJson('/api/memberships/brands')->assertOk()->json();

        $this->assertSame([$this->brand->id], collect($brands)->pluck('id')->all());
    }

    public function test_record_payment_creates_a_membership(): void
    {
        $this->actingAsSuperAdmin();
        $plan = $this->tier1();

        $this->postJson('/api/memberships/record-payment', [
            'affiliate_id' => $this->brand->id,
            'email' => 'new@example.com',
            'membership_plan_id' => $plan->id,
            'amount_sen' => $plan->fee_sen,
            'idempotency_key' => 'key-record-1',
        ])->assertOk()->assertJson([
            'affiliate_id' => $this->brand->id,
            'email' => 'new@example.com',
            'plan_id' => $plan->id,
            'status' => 'active',
        ]);

        $this->assertDatabaseHas('memberships', [
            'affiliate_id' => $this->brand->id,
            'email' => 'new@example.com',
        ]);
    }

    public function test_record_payment_rejects_a_brand_without_membership(): void
    {
        $this->actingAsSuperAdmin();
        $plan = $this->tier1();
        $thirdParty = Affiliate::query()->create(['business_name' => 'Affiliate X', 'markup_pct' => 8, 'status' => 'active', 'is_owned' => false]);

        $this->postJson('/api/memberships/record-payment', [
            'affiliate_id' => $thirdParty->id,
            'email' => 'new@example.com',
            'membership_plan_id' => $plan->id,
            'amount_sen' => $plan->fee_sen,
            'idempotency_key' => 'key-record-x',
        ])->assertUnprocessable()->assertJsonValidationErrors('affiliate_id');
    }

    public function test_record_payment_requires_reason_when_amount_deviates_from_plan_fee(): void
    {
        $this->actingAsSuperAdmin();
        $plan = $this->tier1();

        $this->postJson('/api/memberships/record-payment', [
            'affiliate_id' => $this->brand->id,
            'email' => 'promo@example.com',
            'membership_plan_id' => $plan->id,
            'amount_sen' => $plan->fee_sen + 100, // deviates, no reason
            'idempotency_key' => 'key-record-2',
        ])->assertUnprocessable()->assertJsonValidationErrors('reason');
    }

    public function test_record_payment_accepts_deviation_with_a_reason(): void
    {
        $this->actingAsSuperAdmin();
        $plan = $this->tier1();

        $this->postJson('/api/memberships/record-payment', [
            'affiliate_id' => $this->brand->id,
            'email' => 'promo@example.com',
            'membership_plan_id' => $plan->id,
            'amount_sen' => 500,
            'reason' => 'promo discount',
            'idempotency_key' => 'key-record-3',
        ])->assertOk();
    }

    // --- ADR-068 PR-3: the per-member detail ---

    public function test_show_returns_state_fee_payments_and_checkout_attempts(): void
    {
        $this->actingAsSuperAdmin();
        $plan = $this->tier1();
        $admin = AdminUser::factory()->create(['role' => 'super_admin', 'name' => 'Ops Lead']);

        // One admin-recorded fee (creates the membership).
        $membership = app(MembershipFeeService::class)->recordFeePaid(
            $this->brand->id, 'detail@example.com', $plan->id, $plan->fee_sen, $admin->id, null, 'key-detail-1', Region::MY,
        );

        // A failed self-serve attempt for the same email — must be visible.
        MembershipCheckoutAttempt::query()->create([
            'affiliate_id' => $this->brand->id,
            'email' => 'detail@example.com',
            'membership_plan_id' => $plan->id,
            'fee_sen' => $plan->fee_sen,
            'total_charged_sen' => $plan->fee_sen + 100,
            'channel_code' => 'fpx',
            'gateway' => 'chip',
            'subscription_number' => 'MS-DETAILTEST',
            'idempotency_key' => 'idem-detail',
            'status' => 'failed',
        ]);

        $response = $this->getJson("/api/memberships/{$membership->id}")->assertOk();

        $response->assertJsonPath('member.email', 'detail@example.com')
            ->assertJsonPath('member.status', 'active')
            ->assertJsonPath('fee_payments.0.source', 'Admin — Ops Lead')
            ->assertJsonPath('fee_payments.0.amount_sen', $plan->fee_sen)
            ->assertJsonPath('checkout_attempts.0.subscription_number', 'MS-DETAILTEST')
            ->assertJsonPath('checkout_attempts.0.status', 'failed')
            ->assertJsonPath('orders_summary.count', 0);

        $this->assertNotNull($response->json('fee_payments.0.ledger_entry_id'));
    }

    public function test_show_marks_a_self_serve_fee_payment_as_such(): void
    {
        $this->actingAsSuperAdmin();
        $plan = $this->tier1();

        $membership = app(MembershipFeeService::class)->recordFeePaid(
            $this->brand->id, 'selfserve@example.com', $plan->id, $plan->fee_sen, null, null, 'key-detail-2', Region::MY,
        );

        $this->getJson("/api/memberships/{$membership->id}")
            ->assertOk()
            ->assertJsonPath('fee_payments.0.source', 'Self-serve');
    }

    /** ADR-068 2026-10-13 addendum, decision 10: the member page lists renewal reminders. */
    public function test_show_lists_renewal_reminders_newest_first(): void
    {
        $this->actingAsSuperAdmin();
        $plan = $this->tier1();
        $membership = Membership::query()->create([
            'affiliate_id' => $this->brand->id, 'email' => 'r@example.com', 'membership_plan_id' => $plan->id,
            'status' => 'active', 'cycle_started_at' => now(), 'quota_remaining_minor' => 1, 'expires_at' => now()->addDay(),
        ]);
        $membership->reminders()->create([
            'kind' => MembershipReminder::KIND_BEFORE, 'expires_at' => now()->subDays(29), 'status' => MembershipReminder::STATUS_SENT, 'attempts' => 1, 'sent_at' => now()->subDays(32),
        ]);
        $membership->reminders()->create([
            'kind' => MembershipReminder::KIND_BEFORE, 'expires_at' => now()->addDay(), 'status' => MembershipReminder::STATUS_FAILED, 'attempts' => 3, 'error' => 'mail API down',
        ]);

        $this->getJson("/api/memberships/{$membership->id}")
            ->assertOk()
            ->assertJsonCount(2, 'reminders')
            ->assertJsonPath('reminders.0.status', 'failed')
            ->assertJsonPath('reminders.0.error', 'mail API down')
            ->assertJsonPath('reminders.1.kind', 'before')
            ->assertJsonPath('reminders.1.status', 'sent');
    }
}
