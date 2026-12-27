<?php

namespace Tests\Feature\Region;

use App\Jobs\SendMembershipReceiptJob;
use App\Models\FxQuote;
use App\Models\LedgerEntry;
use App\Models\Membership;
use App\Models\MembershipCheckoutAttempt;
use App\Models\MembershipFeeRecord;
use App\Models\MembershipPlan;
use App\Models\MembershipQuotaDebit;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\PlatformSettings;
use App\Services\Currency\Presentment;
use App\Services\Membership\BuyerPromo;
use App\Services\Membership\MembershipAttemptClosedException;
use App\Services\Membership\MembershipCheckoutAttemptStatus;
use App\Services\Membership\MembershipFeeService;
use App\Services\Membership\MembershipQuotaService;
use App\Services\Membership\MembershipRegionMismatchException;
use App\Services\Membership\MembershipSessionTokenService;
use App\Services\Membership\MembershipSubscriptionService;
use App\Services\Payment\Charge;
use App\Services\Pricing\PricingBasis;
use App\Services\Region\Region;
use App\Services\Region\RegionClosedException;
use App\Services\Region\RegionPrice;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\OffersMembershipPayment;
use Tests\Support\ForeignCheckout;
use Tests\TestCase;

/**
 * ADR-154 2026-12-15 PR 5 addendum, points 7–11 (PR 5b): a membership is
 * priced and holds its quota in the currency of the region it was bought
 * in, works only there, and its checkout attempt keeps a charge set beside
 * its MYR book.
 */
class ForeignMembershipTest extends TestCase
{
    use ForeignCheckout;
    use OffersMembershipPayment;
    use RefreshDatabase;

    private MembershipPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        PlatformSettings::current()->update(['membership_enabled' => true]);
        $this->plan = MembershipPlan::query()->where('name', 'Tier 2')->firstOrFail();
        // Point 10's launch price for Pass Sultan in Singapore.
        $this->plan->prices()->create(['currency' => 'SGD', 'fee_minor' => 630, 'quota_minor' => 19000]);
    }

    private function member(string $region, int $quota, array $overrides = []): Membership
    {
        return Membership::query()->create(array_merge([
            'affiliate_id' => $this->primaryAffiliate()->id,
            'email' => 'buyer@example.com',
            'membership_plan_id' => $this->plan->id,
            'region' => $region,
            'status' => 'active',
            'cycle_started_at' => now(),
            'quota_remaining_minor' => $quota,
            'expires_at' => now()->addDays(20),
        ], $overrides));
    }

    private function sgdMethod(): void
    {
        PaymentMethod::query()->create([
            'channel_code' => 'paynow_m', 'method_key' => 'paynow', 'label' => 'PayNow',
            'category' => 'ewallet', 'gateway' => 'hitpay', 'currency' => 'SGD', 'is_active' => true,
            'percentage_rate' => 1, 'flat_fee_minor' => 0, 'min_order_minor' => 0,
            'offered_storefront' => false, 'offered_membership' => true, 'offered_reseller_topup' => false,
        ]);
        $this->app->bind('payment-gateway.hitpay', fn () => $this->gateway());
    }

    private function subscribe(Region $region, string $key = 'idem-sg'): MembershipCheckoutAttempt
    {
        return app(MembershipSubscriptionService::class)->initiate($this->primaryAffiliate()->id, 'buyer@example.com', $this->plan->id, 'paynow_m', [], $key, $region);
    }

    public function test_the_quota_read_into_myr_converts_back_within_one_step(): void
    {
        mt_srand(154);
        foreach (range(1, 500) as $_) {
            $region = [Region::SG, Region::PH][mt_rand(0, 1)];
            $rate = (string) (mt_rand(1, 400_000) / 10_000);
            $buffer = mt_rand(0, 300);
            $quota = mt_rand(0, 2_000_000);

            $myr = Presentment::inverse($quota, $region, $rate, $buffer);
            $debit = Presentment::convert($myr, $region, $rate, $buffer);

            $this->assertLessThanOrEqual($region->quotaShortfallMinor(), $debit - $quota, "{$region->value} {$rate} +{$buffer}bps, quota {$quota}");
            $this->assertGreaterThan($quota, Presentment::convert($myr + 1, $region, $rate, $buffer), 'the read is the most MYR that fits');
        }
        $this->assertSame(0, Region::MY->quotaShortfallMinor());
    }

    public function test_a_singapore_member_gets_the_member_price_and_spends_quota_in_sgd(): void
    {
        $this->quote('SGD', self::SGD_PER_MYR);
        $member = $this->member('SG', 19000);

        $order = $this->service()->initiate($this->request(['membershipId' => $member->id, 'packageMarkupPercent' => 10.0]), $this->gateway())->fresh();

        $this->assertSame(PricingBasis::Member, $order->pricing_basis);
        // The debit is the member price in SGD, booked once on the order's quote.
        $this->assertSame(RegionPrice::at(Region::SG, now())->convert($order->member_quota_sen), $order->member_quota_minor);
        $this->assertSame($order->member_quota_minor, MembershipQuotaDebit::query()->where('order_id', $order->id)->value('amount_minor'));
        $this->assertSame(19000 - $order->member_quota_minor, $member->fresh()->quota_remaining_minor);
    }

    public function test_a_malaysian_membership_gives_no_member_price_abroad(): void
    {
        $this->quote('SGD', self::SGD_PER_MYR);
        $member = $this->member('MY', 30000);

        $order = $this->service()->initiate($this->request(['membershipId' => $member->id]), $this->gateway())->fresh();

        $this->assertSame(PricingBasis::Standard, $order->pricing_basis);
        $this->assertSame(30000, $member->fresh()->quota_remaining_minor);
    }

    public function test_a_debit_past_the_quota_by_less_than_a_step_takes_the_rest_and_no_more(): void
    {
        $member = $this->member('PH', 50);
        $quota = new MembershipQuotaService;
        [$a, $b, $c] = Order::factory()->count(3)->create()->modelKeys();

        $this->assertFalse($quota->decrement($member->id, $a, 150, 99));
        $this->assertTrue($quota->decrement($member->id, $b, 120, 99));
        $this->assertSame(0, $member->fresh()->quota_remaining_minor);
        $this->assertSame(50, MembershipQuotaDebit::query()->where('order_id', $b)->value('amount_minor'));
        // Malaysia keeps today's rule: no shortfall at all.
        $this->assertFalse($quota->decrement($this->member('MY', 50, ['email' => 'my@example.com'])->id, $c, 51));
    }

    public function test_a_singapore_subscription_is_charged_in_sgd_and_booked_in_myr(): void
    {
        $quote = $this->quote('SGD', self::SGD_PER_MYR);
        $this->sgdMethod();

        $attempt = $this->subscribe(Region::SG)->fresh();

        $this->assertSame(['SG', 'SGD', $quote->id, 630], [$attempt->region, $attempt->currency, $attempt->fx_quote_id, $attempt->charge_fee_minor]);
        $this->assertTrue($attempt->expectedCharge()->equals(new Charge('SGD', $attempt->charge_amount_minor)));
        $this->assertSame((int) round(630 / (float) self::SGD_PER_MYR), $attempt->fee_sen);
        $this->assertSame((int) round($attempt->charge_amount_minor / (float) self::SGD_PER_MYR), $attempt->total_charged_sen);

        app(MembershipSubscriptionService::class)->applyPaid($attempt, $attempt->expectedCharge(), null);

        $membership = Membership::query()->where('email', 'buyer@example.com')->sole();
        $this->assertSame(['SG', 19000], [$membership->region, $membership->quota_remaining_minor]);
        // The ledger credits the MYR book, as every fee.
        $this->assertSame($attempt->fee_sen, MembershipFeeRecord::query()->sole()->amount_sen);
        $this->assertSame($attempt->fee_sen, LedgerEntry::query()->where('type', 'membership_fee')->sole()->amount);
    }

    /** 2026-12-17 pre-launch addendum, point 6: a fresh RM attempt is never handed back to a subscribe from /sg; the subscribe is refused (PR 5 point 8). */
    public function test_a_pending_attempt_of_another_region_is_not_reused(): void
    {
        $this->quote('SGD', self::SGD_PER_MYR);
        $this->sgdMethod();
        $ringgit = MembershipCheckoutAttempt::query()->create([
            'affiliate_id' => $this->primaryAffiliate()->id, 'email' => 'buyer@example.com', 'membership_plan_id' => $this->plan->id,
            'fee_sen' => $this->plan->fee_sen, 'total_charged_sen' => $this->plan->fee_sen + 100, 'channel_code' => 'fpx', 'gateway' => 'chip',
            'subscription_number' => 'MS-MY-1', 'idempotency_key' => 'idem-my', 'status' => MembershipCheckoutAttemptStatus::Pending->value,
            'checkout_url' => 'https://gate.chip-in.asia/p/ringgit',
        ]);

        try {
            $this->subscribe(Region::SG);
            $this->fail('expected the open Malaysian payment to refuse the subscribe');
        } catch (MembershipAttemptClosedException $e) {
            $this->assertStringContainsString('payment in Malaysia is still open', $e->getMessage());
        }
        $this->assertSame([$ringgit->id], MembershipCheckoutAttempt::query()->pluck('id')->all());
    }

    public function test_a_region_with_no_quote_is_closed_and_writes_no_attempt(): void
    {
        $this->sgdMethod();

        try {
            $this->subscribe(Region::SG);
            $this->fail('expected the region to be closed');
        } catch (RegionClosedException) {
            $this->assertSame(0, MembershipCheckoutAttempt::query()->count());
        }
    }

    public function test_a_plan_with_no_price_in_the_region_is_not_offered_there(): void
    {
        $this->quote('SGD', self::SGD_PER_MYR);
        $this->sgdMethod();
        $this->plan->prices()->delete();

        $this->expectException(MembershipAttemptClosedException::class);
        $this->subscribe(Region::SG);
    }

    public function test_a_subscribe_while_a_membership_is_active_in_another_region_is_refused(): void
    {
        $this->quote('SGD', self::SGD_PER_MYR);
        $this->sgdMethod();
        $this->member('MY', 30000);

        $this->expectException(MembershipAttemptClosedException::class);
        $this->expectExceptionMessage('Your membership is in Malaysia');
        $this->subscribe(Region::SG);
    }

    public function test_a_fee_paid_in_another_region_applies_nothing_and_alerts_once(): void
    {
        Log::spy();
        $this->quote('SGD', self::SGD_PER_MYR);
        $this->sgdMethod();
        $attempt = $this->subscribe(Region::SG)->fresh();
        // A Malaysian membership began between the subscribe and the payment.
        $member = $this->member('MY', 30000);
        $service = app(MembershipSubscriptionService::class);

        $service->applyPaid($attempt, $attempt->expectedCharge(), null);
        $service->applyPaid($attempt->fresh(), $attempt->expectedCharge(), null);

        $this->assertSame(MembershipCheckoutAttemptStatus::NeedsReview, $attempt->fresh()->status);
        $this->assertSame(0, MembershipFeeRecord::query()->count());
        $this->assertSame(0, LedgerEntry::query()->where('type', 'membership_fee')->count());
        $this->assertSame(['MY', 30000], [$member->fresh()->region, $member->fresh()->quota_remaining_minor]);
        Log::shouldHaveReceived('critical')->once();
    }

    public function test_an_expired_membership_reactivates_in_the_new_region_and_an_admin_cannot_pay_an_active_one_abroad(): void
    {
        $fees = app(MembershipFeeService::class);
        $this->member('SG', 0, ['expires_at' => now()->subDay(), 'status' => 'expired']);

        $membership = $fees->recordFeePaid($this->primaryAffiliate()->id, 'buyer@example.com', $this->plan->id, 1990, null, null, 'MS-1', Region::MY);
        $this->assertSame(['MY', 30000], [$membership->region, $membership->quota_remaining_minor]);

        $this->member('SG', 100, ['email' => 'sg@example.com']);
        $this->expectException(MembershipRegionMismatchException::class);
        $fees->recordFeePaid($this->primaryAffiliate()->id, 'sg@example.com', $this->plan->id, 1990, 1, 'manual', 'MS-2', Region::MY);
    }

    public function test_a_cycle_refills_the_quota_in_the_memberships_currency(): void
    {
        $sg = $this->member('SG', 5, ['cycle_started_at' => now()->subDays(31)]);
        $my = $this->member('MY', 5, ['email' => 'my@example.com', 'cycle_started_at' => now()->subDays(31)]);

        Artisan::call('app:reset-membership-cycles');

        $this->assertSame(19000, $sg->fresh()->quota_remaining_minor);
        $this->assertSame(30000, $my->fresh()->quota_remaining_minor);
    }

    public function test_a_malaysian_attempt_keeps_no_charge_set(): void
    {
        $this->assertFalse(FxQuote::query()->exists());
        $columns = RegionPrice::malaysia()->bookFee(1990, 2090);

        $this->assertSame(['region' => 'MY', 'currency' => 'MYR', 'fee_sen' => 1990, 'total_charged_sen' => 2090], $columns);
    }

    /** 5c: the membership API carries each amount only as a money object (5c step 2 dropped the `*_sen` keys). */
    public function test_the_membership_api_carries_money_objects_in_the_membership_currency(): void
    {
        $member = $this->member('SG', 18750);
        Order::factory()->create(['customer_email' => 'buyer@example.com', 'final_amount' => 1080, 'currency' => 'SGD', 'region' => 'SG', 'charge_amount_minor' => 336]);
        $token = app(MembershipSessionTokenService::class)->issue($this->primaryAffiliate()->id, 'buyer@example.com');

        $me = $this->getJson('/api/membership/me', ['Authorization' => "Bearer {$token}"])->assertOk();
        $me->assertJsonPath('membership.quota_remaining_money', ['minor' => 18750, 'currency' => 'SGD', 'display' => 'S$187.50']);
        // ADR-154 PR 7b addendum, point 13: the storefront applies a quota only in its own region.
        $me->assertJsonPath('membership.region', 'SG');
        $me->assertJsonPath('order_history.0.final_amount_money.display', 'S$3.36');

        $this->assertSame([], preg_grep('/_sen$/', array_keys($me->json('membership'))));
        $this->offerMembershipPayment();
        $offer = $this->getJson('/api/membership/offer')->assertOk();
        $tier2 = collect($offer->json('plans'))->firstWhere('id', $member->membership_plan_id);
        $this->assertSame([], preg_grep('/_sen$/', array_keys($tier2)));
        $this->assertSame([1990, 'MYR'], [$tier2['fee_money']['minor'], $tier2['fee_money']['currency']]);
        $this->assertSame('RM19.90', $tier2['fee_money']['display']);
        $this->assertSame('RM19.90', collect($this->getJson('/api/membership/plans')->json())->firstWhere('name', 'Tier 2')['fee_money']['display']);
    }

    public function test_a_foreign_members_messages_name_their_own_currency(): void
    {
        config(['services.storefront.url' => 'https://pekangame.com']);
        Http::fake(['*/emails' => Http::response(['success' => true], 200)]);
        $member = $this->member('SG', 19000);

        // The queue is faked in setUp(), so the job is run by hand.
        app()->call([new SendMembershipReceiptJob($member->id, 'subscription', 630, 'SGD'), 'handle']);

        Http::assertSent(fn ($request) => str_contains($request['html'], 'Amount paid: S$6.30'));
        // Item 229: "Manage membership" opens the member's own region, never Malaysia's plans.
        Http::assertSent(fn ($request) => str_contains($request['html'], 'https://pekangame.com/sg/membership')
            && ! str_contains($request['html'], 'https://pekangame.com/membership'));
        $this->assertSame('S$6.30', Money::format($member->planFee()));
        $this->assertSame('RM19.90', Money::format($this->member('MY', 1, ['email' => 'my@example.com'])->planFee()));
    }

    public function test_a_paid_foreign_subscription_receipts_what_the_customer_paid(): void
    {
        $this->quote('SGD', self::SGD_PER_MYR);
        $this->sgdMethod();
        $attempt = $this->subscribe(Region::SG)->fresh();

        app(MembershipSubscriptionService::class)->applyPaid($attempt, $attempt->expectedCharge(), null);

        Queue::assertPushed(SendMembershipReceiptJob::class, fn (SendMembershipReceiptJob $job) => [$job->amountSen, $job->currency] === [630, 'SGD']);
    }

    /** ADR-154 2026-12-16 PR 7 addendum, point 9: the card is judged on the order and shown in its currency. */
    public function test_a_foreign_orders_membership_promo_is_in_its_currency(): void
    {
        $quote = $this->quote('SGD', self::SGD_PER_MYR);
        $this->sgdMethod();
        $price = RegionPrice::at(Region::SG, now());
        $order = Order::factory()->create([
            'region' => 'SG', 'currency' => 'SGD', 'fx_quote_id' => $quote->id,
            'cost_price' => 900, 'selling_price' => 1100, 'markup_percent' => 22.22, 'promo_discount_sen' => 0,
            'charge_selling_minor' => $price->convert(1100), 'charge_promo_minor' => 0, 'charge_amount_minor' => $price->convert(1100),
        ]);

        $card = (new \ReflectionMethod(BuyerPromo::class, 'membership'))->invoke(app(BuyerPromo::class), $order, 0);

        $this->assertSame(['SGD', 630], [$card['fee_from_money']['currency'], $card['fee_from_money']['minor']]);
        $this->assertSame('SGD', $card['member_price_money']['currency']);
        $this->assertSame([], preg_grep('/_sen$/', array_keys($card)));
        $this->assertSame($order->charge_selling_minor - $card['member_price_money']['minor'], $card['saving_money']['minor']);
        $this->assertGreaterThan(0, $card['saving_money']['minor']);
    }

    /** PRD §16 item 238: `charge_selling_minor` is already after the promo, so the saving never takes it off again. */
    public function test_a_foreign_promo_orders_saving_is_against_what_was_charged(): void
    {
        $quote = $this->quote('SGD', self::SGD_PER_MYR);
        $this->sgdMethod();
        $price = RegionPrice::at(Region::SG, now());
        $order = Order::factory()->create([
            'region' => 'SG', 'currency' => 'SGD', 'fx_quote_id' => $quote->id,
            'cost_price' => 900, 'selling_price' => 1060, 'markup_percent' => 22.22, 'promo_discount_sen' => 40,
            'charge_selling_minor' => $price->convert(1060), 'charge_promo_minor' => $price->convert(40), 'charge_amount_minor' => $price->convert(1060),
        ]);

        $card = (new \ReflectionMethod(BuyerPromo::class, 'membership'))->invoke(app(BuyerPromo::class), $order, 0);

        $this->assertNotNull($card['saving_money']);
        $this->assertSame($order->charge_selling_minor - $card['member_price_money']['minor'], $card['saving_money']['minor']);
    }

    public function test_a_foreign_order_with_no_plan_priced_in_its_currency_is_offered_no_membership(): void
    {
        $quote = $this->quote('PHP', self::PHP_PER_MYR);
        $order = Order::factory()->create(['region' => 'PH', 'currency' => 'PHP', 'fx_quote_id' => $quote->id, 'charge_amount_minor' => 1700]);

        $this->assertNull((new \ReflectionMethod(BuyerPromo::class, 'membership'))->invoke(app(BuyerPromo::class), $order, 0));
    }
}
