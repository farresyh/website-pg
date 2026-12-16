<?php

namespace Tests\Feature\NightMarket;

use App\Models\AdminUser;
use App\Models\Game;
use App\Models\NightMarketCard;
use App\Models\Order;
use App\Models\Package;
use App\Models\PlatformSettings;
use App\Models\PromoCode;
use App\Services\Campaign\CampaignService;
use App\Services\Fulfillment\OrderFulfillmentService;
use App\Services\Fulfillment\OrderSettlementService;
use App\Services\NightMarket\NightMarketCardService;
use App\Services\NightMarket\NightMarketOffer;
use App\Services\NightMarket\NightMarketTerms;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\PaymentStatus;
use App\Services\Payment\OrderPaymentOutcomeService;
use App\Services\Pricing\OrderPricingResolver;
use App\Services\Pricing\PricingBasis;
use App\Services\Region\RegionPrice;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CheckoutControllerFixtures;
use Tests\TestCase;

/**
 * ADR-141 decisions 2, 11–17 (item 187 PR 3a): a Night Market card at
 * checkout — priced from the stored cut, a basis of its own, the verified
 * email, never with a promo code — and its life as the fourth checkout
 * instrument (reserved, given back on a failed payment or a full delivery
 * failure, spent on delivery or a partial one).
 */
class NightMarketCheckoutTest extends TestCase
{
    use CheckoutControllerFixtures;
    use RefreshDatabase;

    private Game $game;

    private Package $package;

    protected function setUp(): void
    {
        parent::setUp();

        // Saturday 13:00 Malaysia: inside the 2026-11-27 window.
        $this->travelTo(CarbonImmutable::parse('2026-11-28 13:00:00', 'Asia/Kuala_Lumpur'));

        $this->bindGateway();
        ['game' => $this->game, 'package' => $this->package] = $this->gameAndPackage([], [
            'cost_price' => 2000,
            'standard_selling_price' => 2300,
            'markup_percent' => 15,
        ]);
        PlatformSettings::current()->update(['night_market_enabled' => true]);
        $this->primaryAffiliate()->update(['night_market_enabled' => true, 'is_owned' => true]);
    }

    private function card(array $overrides = []): NightMarketCard
    {
        return NightMarketCard::query()->create(array_merge([
            'affiliate_id' => $this->primaryAffiliate()->id,
            'email' => 'verified@example.com',
            'week_key' => '2026-11-27',
            'game_id' => $this->game->id,
            'package_id' => $this->package->id,
            'cut_permille' => 750,
        ], $overrides));
    }

    private function checkout(NightMarketCard $card, array $overrides = [], ?string $email = 'verified@example.com')
    {
        $headers = $email === null ? [] : ['Authorization' => 'Bearer '.$this->membershipToken($email)];

        return $this->postJson('/api/checkout', $this->payload($this->game, $this->package, array_merge([
            'customer_email' => 'typed@example.com',
            'night_market_card_id' => $card->id,
        ], $overrides)), $headers);
    }

    public function test_a_card_prices_the_order_on_its_own_basis_and_reserves_the_card(): void
    {
        $card = $this->card();

        $this->checkout($card)->assertCreated();

        $order = Order::query()->sole();
        $this->assertSame('night-market', $order->pricing_basis->value);
        // margin 300, cut 75% = 225: 2000 + 75.
        $this->assertSame(2075, $order->selling_price);
        $this->assertSame(75, $order->platform_profit);
        $this->assertSame(0, $order->affiliate_profit);
        $this->assertSame(2300, $order->normal_selling_price);
        $this->assertNull($order->membership_id);
        $this->assertSame($card->id, $order->night_market_card_id);
        // Decision 2: the verified email, never the typed one.
        $this->assertSame('verified@example.com', $order->customer_email);

        $card->refresh();
        $this->assertSame(NightMarketCard::STATUS_RESERVED, $card->status);
        $this->assertSame($order->id, $card->order_id);
    }

    public function test_the_total_preview_prices_the_card_and_shows_the_saving(): void
    {
        $card = $this->card();

        $this->postJson('/api/checkout/preview-totals', [
            'game_id' => $this->game->id,
            'package_id' => $this->package->id,
            'channel_code' => 'FPX_ABMB',
            'night_market_card_id' => $card->id,
        ], ['Authorization' => 'Bearer '.$this->membershipToken('verified@example.com')])
            ->assertOk()
            ->assertJsonPath('selling_price_money.minor', 2075)
            ->assertJsonPath('night_market_saving_money.minor', 225);
    }

    public function test_a_card_and_a_promo_code_are_refused_together(): void
    {
        $this->checkout($this->card(), ['promo_code' => 'KLUQ'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('promo_code');

        $this->assertSame(0, Order::query()->count());
    }

    public function test_a_card_needs_the_verified_email_it_was_dealt_to(): void
    {
        $card = $this->card();

        $this->checkout($card, [], email: null)->assertUnprocessable()->assertJsonValidationErrors('night_market_card_id');
        $this->checkout($card, [], email: 'someone-else@example.com')->assertUnprocessable()->assertJsonValidationErrors('night_market_card_id');
        $this->assertSame(0, Order::query()->count());
    }

    public function test_a_card_is_refused_outside_the_window_off_switch_or_on_another_package(): void
    {
        $card = $this->card();

        $this->travelTo(CarbonImmutable::parse('2026-11-30 00:00:01', 'Asia/Kuala_Lumpur'));
        $this->checkout($card)->assertUnprocessable()->assertJsonValidationErrors('night_market_card_id');

        $this->travelTo(CarbonImmutable::parse('2026-11-28 13:00:00', 'Asia/Kuala_Lumpur'));
        PlatformSettings::current()->update(['night_market_enabled' => false]);
        $this->checkout($card)->assertUnprocessable()->assertJsonValidationErrors('night_market_card_id');

        PlatformSettings::current()->update(['night_market_enabled' => true]);
        $other = Package::query()->create(array_merge($this->package->only(['game_id', 'supplier_id', 'cost_price', 'standard_selling_price', 'markup_percent', 'is_active']), ['name' => 'Other', 'supplier_package_ref' => 'OTHER']));
        $this->postJson('/api/checkout', $this->payload($this->game, $other, ['night_market_card_id' => $card->id]), ['Authorization' => 'Bearer '.$this->membershipToken('verified@example.com')])
            ->assertUnprocessable()->assertJsonValidationErrors('night_market_card_id');

        $this->assertSame(0, Order::query()->count());
    }

    public function test_a_used_card_cannot_be_used_again(): void
    {
        $card = $this->card();
        $this->checkout($card)->assertCreated();

        $this->checkout($card)->assertUnprocessable()->assertJsonValidationErrors('night_market_card_id');
        $this->assertSame(1, Order::query()->count());
    }

    public function test_one_player_account_gets_one_card_per_package_whichever_email(): void
    {
        $first = $this->card();
        $second = $this->card(['email' => 'second@example.com']);

        $this->checkout($first)->assertCreated();
        // The same MLBB account (player 123456789) through a second email: refused at reservation.
        $this->checkout($second, [], email: 'second@example.com')->assertUnprocessable()->assertJsonPath('code', 'checkout_closed');

        $this->assertSame(NightMarketCard::STATUS_AVAILABLE, $second->fresh()->status);
        $this->assertSame(PaymentStatus::Failed, Order::query()->latest('id')->first()->payment_status);
    }

    public function test_a_failed_payment_gives_the_card_back(): void
    {
        $card = $this->card();
        $this->checkout($card)->assertCreated();
        $order = Order::query()->sole();

        app(OrderPaymentOutcomeService::class)->applyFailed($order);

        $card->refresh();
        $this->assertSame(NightMarketCard::STATUS_AVAILABLE, $card->status);
        $this->assertNull($card->order_id);
    }

    public function test_delivery_spends_the_card(): void
    {
        $card = $this->card();
        $this->checkout($card)->assertCreated();
        $order = Order::query()->sole();

        app(NightMarketCardService::class)->commit($order->id);

        $card->refresh();
        $this->assertSame(NightMarketCard::STATUS_BOUGHT, $card->status);
        $this->assertNotNull($card->bought_at);

        // A bought card is never given back, whatever happens later.
        app(NightMarketCardService::class)->restore($order->id);
        $this->assertSame(NightMarketCard::STATUS_BOUGHT, $card->fresh()->status);
    }

    public function test_a_delivery_through_the_real_seam_spends_the_card(): void
    {
        $card = $this->card();
        $this->checkout($card)->assertCreated();
        $order = Order::query()->sole();
        $order->update(['payment_status' => PaymentStatus::Paid->value, 'paid_at' => now(), 'delivery_status' => DeliveryStatus::NeedsReview->value]);

        app(OrderFulfillmentService::class)->markDeliveredManually($order->fresh(), 'SUP-1', 0.0, null, 'admin@example.com');

        $this->assertSame(NightMarketCard::STATUS_BOUGHT, $card->fresh()->status);
    }

    public function test_the_basis_itself_refuses_a_promo_code(): void
    {
        $pricing = app(OrderPricingResolver::class)->resolveStorefront(2000, 2300, 15.0, 0.0, null, null, RegionPrice::malaysia(), new NightMarketOffer(1, 'verified@example.com', 750, false, NightMarketTerms::from(PlatformSettings::current())));

        $this->assertSame(PricingBasis::NightMarket, $pricing->basis);
        $this->assertTrue(app(CampaignService::class)->refusedOn(new PromoCode, $pricing));
    }

    public function test_a_full_delivery_failure_gives_the_card_back_when_compensated(): void
    {
        $card = $this->card();
        $this->checkout($card)->assertCreated();
        $order = Order::query()->sole();
        $order->update(['payment_status' => PaymentStatus::Paid->value, 'paid_at' => now(), 'delivery_status' => DeliveryStatus::Failed->value]);

        app(OrderSettlementService::class)->settle($order->fresh(), $this->adminUserId());

        $this->assertSame(NightMarketCard::STATUS_AVAILABLE, $card->fresh()->status);
    }

    private function adminUserId(): int
    {
        return AdminUser::factory()->create(['role' => 'super_admin'])->id;
    }
}
