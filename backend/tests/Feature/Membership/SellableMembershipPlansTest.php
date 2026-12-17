<?php

namespace Tests\Feature\Membership;

use App\Models\AdminUser;
use App\Models\MembershipPlan;
use App\Models\PaymentMethod;
use App\Models\PlatformSettings;
use App\Services\Membership\MembershipSubscriptionService;
use App\Services\Membership\SellableMembershipPlans;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersMembershipPayment;
use Tests\TestCase;

/**
 * ADR-154 2026-12-17 addendum (sold in): a plan is sold in a currency only
 * when a method offered on Membership there can take its fee. Singapore's
 * only method, PayNow, is a QR and a QR is storefront only (ADR-022 decision
 * 9), so a Pass priced in SGD must not show there: no tab, no member badge,
 * no plan list, no buyer promo. Every reader agrees, and a switch in
 * Middleware changes the answer at once.
 */
class SellableMembershipPlansTest extends TestCase
{
    use OffersMembershipPayment;
    use RefreshDatabase;

    private MembershipPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        PlatformSettings::current()->update(['membership_enabled' => true]);
        $this->primaryAffiliate()->update(['regions' => ['SG', 'PH']]);

        $this->plan = MembershipPlan::query()->create(['name' => 'Pass Santai', 'fee_sen' => 690, 'quota_sen' => 33500, 'discount_percent' => 5]);
        $this->plan->prices()->create(['currency' => 'SGD', 'fee_minor' => 690, 'quota_minor' => 33500]);
        $this->plan->prices()->create(['currency' => 'PHP', 'fee_minor' => 11900, 'quota_minor' => 550000]);
        $this->offerMembershipPayment();
    }

    public function test_a_price_with_no_method_to_pay_it_is_not_a_sale(): void
    {
        $this->assertSoldIn('MYR', true);
        $this->assertSoldIn('SGD', false);
        $this->assertSoldIn('PHP', false);
    }

    public function test_a_qr_only_currency_sells_no_plan_however_the_switch_is_set(): void
    {
        $this->method('paynow_a', 'SGD', ['qr_lifetime_seconds' => 480]);

        $this->assertSoldIn('SGD', false);
    }

    public function test_a_method_that_takes_the_fee_sells_the_plan(): void
    {
        $this->method('gcash_a', 'PHP');

        $this->assertSoldIn('PHP', true);
        $this->assertSame(['gcash_a'], app(SellableMembershipPlans::class)->payableChannels($this->plan, 'PHP')->all());
    }

    public function test_a_method_whose_minimum_is_above_the_fee_does_not_sell_it(): void
    {
        $this->method('gcash_a', 'PHP', ['min_order_minor' => 20000]);

        $this->assertSoldIn('PHP', false);
    }

    public function test_the_lowest_charge_reads_the_same_channels(): void
    {
        $this->method('gcash_a', 'PHP', ['percentage_rate' => 2.3]);
        $this->method('dear_a', 'PHP', ['min_order_minor' => 20000, 'percentage_rate' => 0]);

        // The fee-free method's minimum is above ₱119, so it is not the lowest charge.
        $this->assertGreaterThan(11900, app(MembershipSubscriptionService::class)->lowestChargeMinor($this->plan, 'PHP'));
    }

    public function test_a_middleware_switch_opens_and_closes_the_region_at_once(): void
    {
        $gcash = $this->method('gcash_a', 'PHP', ['offered_membership' => false]);
        $this->assertSame([], $this->getJson('/api/membership/plans', ['X-Storefront-Region' => 'PH'])->assertOk()->json());

        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));
        $this->patchJson("/api/middleware/payment-methods/{$gcash->id}/surfaces", [
            'offered_storefront' => true, 'offered_membership' => true, 'offered_reseller_topup' => false,
        ])->assertOk();

        $this->assertSame(['Pass Santai'], array_column($this->getJson('/api/membership/plans', ['X-Storefront-Region' => 'PH'])->json(), 'name'));
        $this->assertTrue($this->capabilities('PH')['membership']);
    }

    private function assertSoldIn(string $currency, bool $sold): void
    {
        $region = ['MYR' => 'MY', 'SGD' => 'SG', 'PHP' => 'PH'][$currency];
        $headers = $region === 'MY' ? [] : ['X-Storefront-Region' => $region];

        $this->assertSame($sold, app(SellableMembershipPlans::class)->in($currency)->isNotEmpty(), "{$currency}: the rule");
        $this->assertSame($sold, $this->capabilities($region)['membership'], "{$currency}: the brand's capabilities");
        $this->assertSame($sold, $this->getJson('/api/membership/plans', $headers)->assertOk()->json() !== [], "{$currency}: the plan list");
        $this->assertSame($sold, $this->getJson('/api/membership/offer', $headers)->assertOk()->json('plans') !== [], "{$currency}: the offer page");
    }

    /** @return array<string, bool> */
    private function capabilities(string $region): array
    {
        return $this->getJson('/api/catalog/branding', $region === 'MY' ? [] : ['X-Storefront-Region' => $region])->assertOk()->json('capabilities');
    }

    private function method(string $channelCode, string $currency, array $overrides = []): PaymentMethod
    {
        return PaymentMethod::query()->create(array_merge([
            'channel_code' => $channelCode, 'label' => $channelCode, 'category' => 'ewallet', 'gateway' => 'hitpay',
            'currency' => $currency, 'is_active' => true, 'percentage_rate' => 1, 'flat_fee_minor' => 0, 'min_order_minor' => 0,
            'offered_storefront' => true, 'offered_membership' => true, 'offered_reseller_topup' => false,
        ], $overrides));
    }
}
