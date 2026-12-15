<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\Affiliate;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\MembershipQuotaDebit;
use App\Models\Order;
use App\Models\PlatformSettings;
use App\Services\Membership\MembershipSessionTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CheckoutControllerFixtures;
use Tests\TestCase;

/** This file: member pricing and quota at checkout. */
class CheckoutControllerMembershipTest extends TestCase
{
    use CheckoutControllerFixtures;
    use RefreshDatabase;

    /**
     * ADR-061 decision 5: a session token minted on another brand's
     * storefront never applies member pricing on this one — the checkout
     * proceeds as a plain guest.
     */
    public function test_a_session_token_from_another_brand_does_not_apply_member_pricing(): void
    {
        $this->bindGateway();
        ['game' => $game, 'package' => $package] = $this->memberPackage();
        PlatformSettings::current()->update(['membership_enabled' => true]);
        $plan = MembershipPlan::query()->where('name', 'Tier 2')->firstOrFail();
        Membership::query()->create([
            'affiliate_id' => $this->primaryAffiliate()->id,
            'email' => 'member@example.com',
            'membership_plan_id' => $plan->id,
            'status' => 'active',
            'cycle_started_at' => now(),
            'quota_remaining_minor' => 2000,
            'expires_at' => now()->addDays(20),
        ]);
        $foreignToken = app(MembershipSessionTokenService::class)->issue(999, 'member@example.com');

        $this->postJson(
            '/api/checkout',
            $this->payload($game, $package, ['customer_email' => 'member@example.com']),
            ['Authorization' => "Bearer {$foreignToken}"],
        )->assertCreated();

        $order = Order::query()->firstOrFail();
        $this->assertSame('standard', $order->pricing_basis->value);
        $this->assertNull($order->membership_id);
    }

    public function test_a_member_with_sufficient_quota_gets_the_member_price_and_decrements_quota(): void
    {
        $this->bindGateway();
        ['game' => $game, 'package' => $package] = $this->memberPackage();
        PlatformSettings::current()->update(['membership_enabled' => true]);
        $plan = MembershipPlan::query()->where('name', 'Tier 2')->firstOrFail();
        $membership = Membership::query()->create([
            'affiliate_id' => $this->primaryAffiliate()->id,
            'email' => 'member@example.com',
            'membership_plan_id' => $plan->id,
            'status' => 'active',
            'cycle_started_at' => now(),
            'quota_remaining_minor' => 2000,
            'expires_at' => now()->addDays(20),
        ]);
        $token = $this->membershipToken('member@example.com');

        $response = $this->postJson(
            '/api/checkout',
            $this->payload($game, $package, ['customer_email' => 'member@example.com']),
            ['Authorization' => "Bearer {$token}"],
        );

        $response->assertCreated();

        $order = Order::query()->firstOrFail();
        $this->assertSame('member', $order->pricing_basis->value);
        $this->assertSame($membership->id, $order->membership_id);
        $this->assertSame('80.00', $order->member_discount_percent);
        $this->assertSame(1200, $order->normal_selling_price);
        $this->assertSame(1040, $order->selling_price);
        $this->assertSame(40, $order->platform_profit); // 1040 - 1000
        $this->assertSame(1040, $order->member_quota_sen);
        $this->assertSame(0, $order->affiliate_profit);

        $this->assertSame(960, $membership->fresh()->quota_remaining_minor); // 2000 - 1040
        $debit = MembershipQuotaDebit::query()->where('order_id', $order->id)->firstOrFail();
        $this->assertSame(1040, $debit->amount_minor);
    }

    /**
     * ADR-068 decision 16: a signed-in member's order is always
     * attributed to their OTP-verified membership email, even when a
     * different address is typed into the checkout contact field — so
     * the order can never go missing from their /membership history.
     */
    public function test_a_member_order_is_stored_under_the_membership_email_not_the_typed_one(): void
    {
        $this->bindGateway();
        ['game' => $game, 'package' => $package] = $this->memberPackage();
        PlatformSettings::current()->update(['membership_enabled' => true]);
        $plan = MembershipPlan::query()->where('name', 'Tier 2')->firstOrFail();
        Membership::query()->create([
            'affiliate_id' => $this->primaryAffiliate()->id,
            'email' => 'real-member@example.com',
            'membership_plan_id' => $plan->id,
            'status' => 'active',
            'cycle_started_at' => now(),
            'quota_remaining_minor' => 5000,
            'expires_at' => now()->addDays(20),
        ]);
        $token = $this->membershipToken('real-member@example.com');

        $this->postJson(
            '/api/checkout',
            $this->payload($game, $package, ['customer_email' => 'typo@example.com', 'customer_name' => 'Real Member']),
            ['Authorization' => "Bearer {$token}"],
        )->assertCreated();

        $order = Order::query()->firstOrFail();
        $this->assertSame('real-member@example.com', $order->customer_email);
        $this->assertSame('Real Member', $order->customer_name); // name is left as typed
    }

    /** ADR-068 decision 16: the bind is keyed on the session, not on member pricing — a quota-exhausted member still gets it. */
    public function test_an_out_of_quota_member_order_is_still_stored_under_the_membership_email(): void
    {
        $this->bindGateway();
        ['game' => $game, 'package' => $package] = $this->memberPackage();
        PlatformSettings::current()->update(['membership_enabled' => true]);
        $plan = MembershipPlan::query()->where('name', 'Tier 2')->firstOrFail();
        Membership::query()->create([
            'affiliate_id' => $this->primaryAffiliate()->id,
            'email' => 'broke-member@example.com',
            'membership_plan_id' => $plan->id,
            'status' => 'active',
            'cycle_started_at' => now(),
            'quota_remaining_minor' => 1, // nowhere near the member price — standard fallback
            'expires_at' => now()->addDays(20),
        ]);
        $token = $this->membershipToken('broke-member@example.com');

        $this->postJson(
            '/api/checkout',
            $this->payload($game, $package, ['customer_email' => 'typo@example.com']),
            ['Authorization' => "Bearer {$token}"],
        )->assertCreated();

        $order = Order::query()->firstOrFail();
        $this->assertSame('standard', $order->pricing_basis->value);
        $this->assertSame('broke-member@example.com', $order->customer_email);
    }

    /**
     * ADR-027's 2026-08-29 continued addendum, decision 4: a member
     * order's `affiliate_profit` is always 0 — the platform absorbs the
     * entire member discount itself. Membership is an owned-brand-only
     * capability, and since ADR-061's 2026-10-30 addendum an owned brand
     * has no markup at all, so even a stored 10% (one that bypassed the
     * forms) is ignored: the member order and the standard control both
     * book `affiliate_profit` 0, and neither snapshots a markup.
     */
    public function test_affiliate_profit_is_zero_for_member_and_standard_orders_even_with_a_stale_stored_markup(): void
    {
        $this->bindGateway();
        ['game' => $game, 'package' => $package] = $this->memberPackage();
        PlatformSettings::current()->update(['membership_enabled' => true]);
        $this->primaryAffiliate()->update(['markup_pct' => 10]);
        $plan = MembershipPlan::query()->where('name', 'Tier 2')->firstOrFail();
        Membership::query()->create([
            'affiliate_id' => $this->primaryAffiliate()->id,
            'email' => 'markup-member@example.com',
            'membership_plan_id' => $plan->id,
            'status' => 'active',
            'cycle_started_at' => now(),
            'quota_remaining_minor' => 2000,
            'expires_at' => now()->addDays(20),
        ]);
        $token = $this->membershipToken('markup-member@example.com');

        $memberResponse = $this->postJson(
            '/api/checkout',
            $this->payload($game, $package, ['customer_email' => 'markup-member@example.com']),
            ['Authorization' => "Bearer {$token}"],
        );
        $memberResponse->assertCreated();
        $memberOrder = Order::query()->where('customer_email', 'markup-member@example.com')->firstOrFail();

        $this->assertSame('member', $memberOrder->pricing_basis->value);
        $this->assertSame('0.00', $memberOrder->affiliate_markup_pct); // the stored 10% is ignored (owned brand)
        $this->assertSame(1040, $memberOrder->selling_price); // unaffected by affiliate markup
        $this->assertSame(0, $memberOrder->affiliate_profit);

        // Control case: same stored markup, no membership token — still no affiliate cut.
        $standardResponse = $this->postJson('/api/checkout', $this->payload($game, $package, [
            'customer_email' => 'no-member@example.com',
            'idempotency_key' => (string) Str::uuid(),
        ]));
        $standardResponse->assertCreated();
        $standardOrder = Order::query()->where('customer_email', 'no-member@example.com')->firstOrFail();

        $this->assertSame('standard', $standardOrder->pricing_basis->value);
        $this->assertSame(1200, $standardOrder->selling_price); // the standard price, not 1200 + 10%
        $this->assertSame(0, $standardOrder->affiliate_profit);
    }

    /**
     * ADR-027 2026-12-07 addendum, decision 1: a member whose remaining quota
     * is below the member price gets the discount on that share only, and the
     * order debits the whole remaining quota (member 1040, standard 1200,
     * quota 500: 160 × 500 ÷ 1040 = 76 saved).
     */
    public function test_a_member_with_short_quota_gets_the_discount_on_the_quota_share_only(): void
    {
        $this->bindGateway();
        ['game' => $game, 'package' => $package] = $this->memberPackage();
        PlatformSettings::current()->update(['membership_enabled' => true]);
        $plan = MembershipPlan::query()->where('name', 'Tier 2')->firstOrFail();
        $membership = Membership::query()->create([
            'affiliate_id' => $this->primaryAffiliate()->id,
            'email' => 'short-member@example.com',
            'membership_plan_id' => $plan->id,
            'status' => 'active',
            'cycle_started_at' => now(),
            'quota_remaining_minor' => 500,
            'expires_at' => now()->addDays(20),
        ]);
        $token = $this->membershipToken('short-member@example.com');

        $this->postJson(
            '/api/checkout',
            $this->payload($game, $package, ['customer_email' => 'short-member@example.com']),
            ['Authorization' => "Bearer {$token}"],
        )->assertCreated();

        $order = Order::query()->firstOrFail();
        $this->assertSame('member', $order->pricing_basis->value);
        $this->assertSame($membership->id, $order->membership_id);
        $this->assertSame(1200, $order->normal_selling_price);
        $this->assertSame(1124, $order->selling_price);
        $this->assertSame(124, $order->platform_profit); // 1124 - 1000
        $this->assertSame(500, $order->member_quota_sen);

        $this->assertSame(0, $membership->fresh()->quota_remaining_minor);
        $this->assertSame(500, MembershipQuotaDebit::query()->where('order_id', $order->id)->sole()->amount_minor);
    }

    /** Decision 1: nothing left (or a saving that rounds to nothing) is a plain Standard order, quota untouched. */
    public function test_a_member_with_no_quota_left_pays_the_standard_price(): void
    {
        $this->bindGateway();
        ['game' => $game, 'package' => $package] = $this->memberPackage();
        PlatformSettings::current()->update(['membership_enabled' => true]);
        $plan = MembershipPlan::query()->where('name', 'Tier 2')->firstOrFail();
        $membership = Membership::query()->create([
            'affiliate_id' => $this->primaryAffiliate()->id,
            'email' => 'poor-member@example.com',
            'membership_plan_id' => $plan->id,
            'status' => 'active',
            'cycle_started_at' => now(),
            'quota_remaining_minor' => 6, // 160 × 6 ÷ 1040 rounds to 0
            'expires_at' => now()->addDays(20),
        ]);
        $token = $this->membershipToken('poor-member@example.com');

        $this->postJson(
            '/api/checkout',
            $this->payload($game, $package, ['customer_email' => 'poor-member@example.com']),
            ['Authorization' => "Bearer {$token}"],
        )->assertCreated();

        $order = Order::query()->firstOrFail();
        $this->assertSame('standard', $order->pricing_basis->value);
        $this->assertNull($order->membership_id);
        $this->assertNull($order->normal_selling_price);
        $this->assertNull($order->member_quota_sen);
        $this->assertSame(1200, $order->selling_price);
        $this->assertSame(6, $membership->fresh()->quota_remaining_minor);
        $this->assertSame(0, MembershipQuotaDebit::query()->count());
    }

    /**
     * No membership feature is a *gate* on checkout (base ADR decision
     * 10) — a garbage/expired token must degrade to exactly the same
     * standard-price behavior as sending no token at all, never a
     * validation error.
     */
    /**
     * ADR-027 decision 20: the kill switch (seeded off pre-launch)
     * gates checkout-time member pricing exactly like it already gates
     * CatalogController's member_price_sen — a still-valid session
     * token from earlier testing must never silently apply member
     * pricing while the feature is meant to be fully invisible.
     */
    public function test_a_member_checks_out_at_the_standard_price_when_the_membership_feature_is_disabled(): void
    {
        $this->bindGateway();
        ['game' => $game, 'package' => $package] = $this->memberPackage();
        PlatformSettings::current()->update(['membership_enabled' => false]);
        $plan = MembershipPlan::query()->where('name', 'Tier 2')->firstOrFail();
        Membership::query()->create([
            'affiliate_id' => $this->primaryAffiliate()->id,
            'email' => 'member@example.com',
            'membership_plan_id' => $plan->id,
            'status' => 'active',
            'cycle_started_at' => now(),
            'quota_remaining_minor' => 2000,
            'expires_at' => now()->addDays(20),
        ]);
        $token = $this->membershipToken('member@example.com');

        $response = $this->postJson(
            '/api/checkout',
            $this->payload($game, $package, ['customer_email' => 'member@example.com']),
            ['Authorization' => "Bearer {$token}"],
        );

        $response->assertCreated();

        $order = Order::query()->firstOrFail();
        $this->assertSame('standard', $order->pricing_basis->value);
        $this->assertNull($order->membership_id);
        $this->assertSame(1200, $order->selling_price);
    }

    public function test_an_invalid_membership_token_checks_out_at_the_standard_price_like_a_guest(): void
    {
        $this->bindGateway();
        ['game' => $game, 'package' => $package] = $this->memberPackage();

        $response = $this->postJson(
            '/api/checkout',
            $this->payload($game, $package),
            ['Authorization' => 'Bearer garbage'],
        );

        $response->assertCreated();

        $order = Order::query()->firstOrFail();
        $this->assertSame('standard', $order->pricing_basis->value);
        $this->assertNull($order->membership_id);
        $this->assertSame(1200, $order->selling_price);
    }
}
