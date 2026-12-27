<?php

namespace Tests\Feature\Campaign;

use App\Models\AdminUser;
use App\Models\Affiliate;
use App\Models\Campaign;
use App\Models\Order;
use App\Models\PromoCode;
use App\Models\PromoCodeRedemption;
use App\Services\Affiliate\AffiliateSubscriptionStatus;
use App\Services\Campaign\CampaignService;
use App\Services\Campaign\EventPromoService;
use App\Services\Campaign\PromoCustomer;
use App\Services\Order\PaymentStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CheckoutControllerFixtures;
use Tests\Support\EventPromoFixtures;
use Tests\Support\PromoCodeFixtures;
use Tests\TestCase;

/**
 * ADR-158 PR 1: an event promo at checkout. Owned brand: cost 421, price
 * 500, so 5% is 25. Affiliate brand: price 556 (wholesale 505), so 5% is 27
 * of the affiliate's 51 and 10% is 55.
 */
class EventPromoCheckoutTest extends TestCase
{
    use CheckoutControllerFixtures;
    use EventPromoFixtures;
    use PromoCodeFixtures;
    use RefreshDatabase;

    private function primary(): Affiliate
    {
        return Affiliate::primary();
    }

    /** @param  array<string, mixed>  $overrides */
    private function order(array $overrides = [], array $headers = []): Order
    {
        $this->postJson('/api/checkout', $this->payload($this->game, $this->package, ['promo_code' => 'XMAS5', ...$overrides]), $headers)->assertCreated();

        return Order::query()->latest('id')->firstOrFail();
    }

    /** @param  array<string, mixed>  $overrides */
    private function assertRefused(string $message, array $overrides = [], array $headers = []): void
    {
        $payload = $this->payload($this->game, $this->package, ['promo_code' => 'XMAS5', ...$overrides]);

        foreach (['/api/checkout/preview-totals', '/api/checkout'] as $path) {
            $response = $this->postJson($path, $payload, $headers)->assertJsonValidationErrors('promo_code');
            $this->assertStringContainsString($message, $response->json('errors.promo_code.0'));
        }
    }

    private function shop(): void
    {
        $this->bindGateway();
        ['game' => $this->game, 'package' => $this->package] = $this->gameAndPackage();
    }

    private mixed $game;

    private mixed $package;

    public function test_on_an_owned_brand_a_returning_customer_uses_it_and_our_profit_pays(): void
    {
        $this->shop();
        $this->eventPromo($this->primary());
        $this->earlierOrder($this->game, ['customer_email' => 'buyer@example.com']);

        $order = $this->order();

        $this->assertSame(475, $order->selling_price);
        $this->assertSame(54, $order->platform_profit);
        $this->assertSame(0, $order->affiliate_profit);
        $this->assertNull($order->attributed_promo_code_id, 'an event promo never takes a customer');
    }

    public function test_on_an_owned_brand_the_margin_floor_stays(): void
    {
        $this->shop();
        $this->eventPromo($this->primary(), ['discount_percent' => 15]);

        $this->assertRefused('cannot be used for this item');
    }

    public function test_on_an_affiliates_brand_the_affiliate_pays_and_may_earn_less_than_zero(): void
    {
        $this->shop();
        $this->eventPromo($this->affiliateWithBalance(10_000), ['discount_percent' => 10]);

        $order = $this->order(headers: self::AFFILIATE_HOST);

        $this->assertSame('affiliate', $order->pricing_basis->value);
        $this->assertSame(556 - 55, $order->selling_price);
        $this->assertSame(505 - 421, $order->platform_profit, 'our cut is what it would have been');
        $this->assertSame(51 - 55, $order->affiliate_profit);
        $this->assertSame($order->selling_price - $order->cost_price, $order->platform_profit + $order->affiliate_profit);
    }

    public function test_a_lapsed_affiliate_is_priced_as_standard_and_still_pays(): void
    {
        $this->shop();
        $this->eventPromo($this->affiliateWithBalance(10_000, AffiliateSubscriptionStatus::Lapsed));

        $order = $this->order(headers: self::AFFILIATE_HOST);

        // 500 + 10% = 550, less 27.
        $this->assertSame('standard', $order->pricing_basis->value);
        $this->assertSame(550 - 27, $order->selling_price);
        $this->assertSame(500 - 421, $order->platform_profit);
        $this->assertSame(50 - 27, $order->affiliate_profit);
    }

    public function test_once_per_customer_on_any_one_detail(): void
    {
        $this->shop();
        $this->eventPromo($this->primary());
        $this->order()->update(['payment_status' => PaymentStatus::Paid]);

        $other = ['customer_email' => 'new@example.com', 'customer_phone' => '0177777777', 'player_id' => '555'];

        $this->assertRefused('once per customer', [...$other, 'customer_email' => 'BUYER@example.com']);
        $this->assertRefused('once per customer', [...$other, 'customer_phone' => '0123456789']);
        $this->assertRefused('once per customer', [...$other, 'player_id' => '123456789']);
        $this->order($other);
    }

    public function test_each_promo_counts_its_own_customers(): void
    {
        $this->shop();
        $this->eventPromo($this->primary());
        $this->eventPromo($this->primary(), ['code' => 'PAYDAY']);

        $this->order()->update(['payment_status' => PaymentStatus::Paid]);
        $this->order(['promo_code' => 'PAYDAY']);

        $this->assertSame(2, PromoCodeRedemption::query()->count());
    }

    public function test_a_full_refund_frees_the_customer_and_a_partial_delivery_does_not(): void
    {
        $this->shop();
        $this->eventPromo($this->primary());
        $first = $this->order();
        $first->update(['payment_status' => PaymentStatus::Paid]);

        app(CampaignService::class)->restore($first->id);
        $second = $this->order();
        $second->update(['payment_status' => PaymentStatus::Paid]);

        app(CampaignService::class)->restore($second->id, 10);
        $this->assertRefused('once per customer');
    }

    public function test_an_abandoned_checkout_of_the_same_promo_is_replaced(): void
    {
        $this->shop();
        $this->eventPromo($this->primary());
        $abandoned = $this->order();
        // The provider says it was cancelled.
        app(CampaignService::class)->restore($abandoned->id);
        $abandoned->update(['payment_status' => PaymentStatus::Failed]);

        $this->assertSame('reserved', PromoCodeRedemption::query()->where('order_id', $this->order()->id)->value('status'));
    }

    public function test_an_unpaid_checkout_is_only_looked_for_inside_its_own_promo(): void
    {
        $this->shop();
        $this->eventPromo($this->primary());
        $this->eventPromo($this->primary(), ['code' => 'PAYDAY']);
        $this->promoCode();
        $unpaid = $this->order();
        $customer = PromoCustomer::forOrder($unpaid->load('game'));
        $holder = fn (string $code) => app(CampaignService::class)->abandonedCheckoutOf($this->primary()->id, $customer, $code)?->id;

        $this->assertSame($unpaid->id, $holder('XMAS5'));
        $this->assertNull($holder('PAYDAY'));
        $this->assertNull($holder('KOL5'), 'an event promo is not "holding a KOL code"');
    }

    public function test_an_order_larger_than_what_is_left_of_the_budget_is_refused(): void
    {
        $this->shop();
        $this->eventPromo($this->primary(), ['budget_sen' => 40]);
        $this->order();

        $this->assertRefused('reached its limit', ['customer_email' => 'b@example.com', 'customer_phone' => '0177777777', 'player_id' => '555']);
    }

    public function test_the_minimum_order_is_on_the_price_before_the_discount(): void
    {
        $this->shop();
        $promo = $this->eventPromo($this->primary(), ['min_order_sen' => 501]);
        $this->assertRefused('below the minimum');

        app(EventPromoService::class)->update($promo, ['min_order_sen' => 500]);
        $this->order();
    }

    public function test_it_is_refused_before_its_start_after_its_end_and_once_ended(): void
    {
        $this->shop();
        Carbon::setTestNow('2026-12-10 04:00:00');
        $promo = $this->eventPromo($this->primary(), ['starts_at' => '2026-12-11 00:00:00', 'ends_at' => '2026-12-12 00:00:00']);
        $this->assertRefused('has not started yet');

        Carbon::setTestNow('2026-12-12 00:00:00');
        $this->assertRefused('has ended');

        Carbon::setTestNow('2026-12-11 01:00:00');
        app(EventPromoService::class)->end($promo);
        $this->assertRefused('has ended');
        Carbon::setTestNow();
    }

    public function test_a_kols_customer_stays_the_kols_when_using_an_event_promo(): void
    {
        $this->shop();
        $kol = $this->promoCode();
        $this->eventPromo($this->primary());
        $first = $this->order(['promo_code' => 'KOL5']);
        $first->update(['payment_status' => PaymentStatus::Paid, 'delivery_status' => 'delivered', 'paid_at' => now()]);
        app(CampaignService::class)->commit($first->id);

        $order = $this->order();

        $this->assertSame($kol->id, $order->attributed_promo_code_id);
        $this->assertNotSame($kol->id, $order->promo_code_id);
        $this->assertSame([$order->id], Order::query()->attributedOnly()->pluck('id')->all(), 'a later order, never a KOL redemption');
    }

    public function test_an_event_order_does_not_stop_a_first_kol_code_but_a_delivered_one_does_as_today(): void
    {
        $this->shop();
        $this->promoCode();
        $this->eventPromo($this->primary());
        $event = $this->order();

        $kol = $this->order(['promo_code' => 'KOL5']);
        $this->assertSame('KOL5', PromoCode::query()->find($kol->promo_code_id)->code);

        $event->update(['delivery_status' => 'delivered']);
        $this->assertRefused('new customers only', ['promo_code' => 'KOL5']);
    }

    public function test_a_delivered_event_order_claims_no_later_order(): void
    {
        $this->shop();
        $this->eventPromo($this->primary());
        $event = $this->order();
        $later = $this->earlierOrder($this->game, ['customer_email' => 'buyer@example.com']);

        app(CampaignService::class)->commit($event->id);

        $this->assertNull($later->fresh()->attributed_promo_code_id);
        $this->assertNull(app(CampaignService::class)->attributionFor($this->primary()->id, PromoCustomer::forOrder($event->load('game'))));
    }

    public function test_no_kol_reader_sees_an_event_promo(): void
    {
        $promo = $this->eventPromo($this->primary());

        $this->assertSame(0, Campaign::query()->count());
        $this->assertTrue($promo->code->campaign->isEvent());

        Sanctum::actingAs(AdminUser::factory()->superAdmin()->create());
        $this->getJson("/api/campaigns/{$promo->id}")->assertNotFound();
        $this->patchJson("/api/promo-codes/{$promo->code->id}", ['budget_sen' => 999_999])->assertNotFound();
        $this->assertSame(3000, $promo->code->fresh()->budget_sen);
        $this->assertSame([], $this->getJson('/api/campaigns')->assertOk()->json('campaigns'));
        $this->assertSame(0, DB::table('llm_report_campaigns')->count());
    }
}
