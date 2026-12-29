<?php

namespace Tests\Feature\Campaign;

use App\Models\AdminUser;
use App\Models\Affiliate;
use App\Models\AffiliateDomain;
use App\Models\AffiliateUser;
use App\Models\EventPromo;
use App\Models\Game;
use App\Models\Order;
use App\Models\Package;
use App\Models\PromoCodeRedemption;
use App\Models\Supplier;
use App\Services\Affiliate\AffiliateStatementService;
use App\Services\Campaign\CampaignService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\EventPromoFixtures;
use Tests\Support\OrderFulfillmentFixtures;
use Tests\TestCase;

/** ADR-158 PR 2: the admin's Event promos tab, the affiliate's portal and its commission statement. */
class EventPromoScreensTest extends TestCase
{
    use EventPromoFixtures;
    use OrderFulfillmentFixtures;
    use RefreshDatabase;

    private Affiliate $brand;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 04:00:00');
        $this->primaryAffiliate();
        $this->brand = $this->affiliateWithBalance(30_000);
        Sanctum::actingAs(AdminUser::factory()->superAdmin()->create());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $overrides */
    private function body(array $overrides = []): array
    {
        return [
            'affiliate_id' => $this->brand->id, 'name' => 'Christmas', 'code' => 'xmas5', 'discount_percent' => 5, 'budget_sen' => 3000,
            'starts_at' => '2026-12-10T04:00:00Z', 'ends_at' => '2026-12-26T04:00:00Z', 'agreement_note' => 'WhatsApp, 9 Dec', ...$overrides,
        ];
    }

    /** RM81.16 less RM4.06, delivered: the affiliate earned RM0.50, we earned RM3.60. */
    private function deliveredOrder(EventPromo $promo, string $number = 'PG-ONE'): Order
    {
        $order = $this->paidOrder([
            'order_number' => $number, 'affiliate_id' => $this->brand->id, 'selling_price' => 7710, 'final_amount' => 7710, 'cost_price' => 7300, 'paid_at' => now(),
            'affiliate_markup_pct' => 10, 'platform_profit' => 360, 'affiliate_profit' => 50, 'promo_code_id' => $promo->code->id, 'promo_discount_sen' => 406,
        ]);
        PromoCodeRedemption::query()->create(['promo_code_id' => $promo->code->id, 'order_id' => $order->id, 'amount_sen' => 406, 'status' => 'reserved']);
        $this->service($this->fakeSupplierAdapter(true, ['supplier_ref' => 'S-'.$number]))->fulfill($order);

        return $order->fresh();
    }

    public function test_only_a_super_admin_reaches_the_tab(): void
    {
        $promo = $this->eventPromo($this->brand);
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'admin']));

        $this->getJson('/api/event-promos')->assertForbidden();
        $this->postJson('/api/event-promos', $this->body())->assertForbidden();
        $this->getJson("/api/event-promos/{$promo->id}")->assertForbidden();
        $this->patchJson("/api/event-promos/{$promo->id}", ['name' => 'X'])->assertForbidden();
        $this->postJson("/api/event-promos/{$promo->id}/end")->assertForbidden();
        $this->getJson("/api/event-promos/check?affiliate_id={$this->brand->id}&discount_percent=5")->assertForbidden();
    }

    public function test_made_edited_and_ended(): void
    {
        $id = $this->postJson('/api/event-promos', $this->body())->assertCreated()->json('id');
        $this->getJson("/api/event-promos/{$id}")->assertOk()
            ->assertJson(['code' => 'XMAS5', 'status' => 'live', 'paid_by_affiliate' => true, 'held_sen' => 3000, 'has_redemptions' => false, 'share_url' => 'https://shop.acme.com/?promo=XMAS5']);

        $this->patchJson("/api/event-promos/{$id}", ['budget_sen' => 5000, 'min_order_sen' => 1000])->assertOk();
        $this->getJson("/api/event-promos/{$id}")->assertJson(['budget_sen' => 5000, 'held_sen' => 5000, 'min_order_sen' => 1000]);

        $this->postJson("/api/event-promos/{$id}/end")->assertOk();
        $this->getJson("/api/event-promos/{$id}")->assertJson(['status' => 'ended', 'held_sen' => 0]);
    }

    public function test_what_the_form_refuses(): void
    {
        $this->postJson('/api/event-promos', $this->body(['budget_sen' => 30_001]))->assertJsonValidationErrors('budget_sen');
        $this->postJson('/api/event-promos', $this->body(['agreement_note' => null]))->assertJsonValidationErrors('agreement_note');
        $this->postJson('/api/event-promos', $this->body(['ends_at' => null, 'starts_at' => null]))->assertJsonValidationErrors(['starts_at', 'ends_at']);
        $this->postJson('/api/event-promos', $this->body(['code' => 'no spaces!']))->assertJsonValidationErrors('code');
        $this->brand->update(['status' => 'inactive']);
        $this->postJson('/api/event-promos', $this->body())->assertJsonValidationErrors('affiliate_id');
        $this->assertSame(0, EventPromo::query()->count());
    }

    public function test_a_kol_campaign_is_not_an_event_promo_on_these_routes(): void
    {
        $kol = $this->postJson('/api/campaigns', ['name' => 'KOL', 'monthly_fee_sen' => 0, 'from_month' => '2026-12'])->assertCreated()->json('id');
        $event = $this->eventPromo($this->brand);

        $this->getJson("/api/event-promos/{$kol}")->assertNotFound();
        $this->postJson("/api/event-promos/{$kol}/end")->assertNotFound();
        $this->getJson("/api/campaigns/{$event->id}")->assertNotFound();
    }

    public function test_the_list_counts_reports_own_sales_and_profit(): void
    {
        $promo = $this->eventPromo($this->brand);
        $this->deliveredOrder($promo);
        $this->eventPromo($this->brand, ['code' => 'LATER', 'starts_at' => now()->addDay()->toIso8601String()]);

        $this->getJson('/api/event-promos')->assertOk()
            ->assertJsonPath('promos.0.status', 'scheduled')
            ->assertJsonPath('promos.0.orders', 0)
            ->assertJson(['promos' => [1 => ['used_sen' => 406, 'pending_sen' => 0, 'held_sen' => 3000 - 406, 'orders' => 1, 'sales_sen' => 7710, 'platform_profit_sen' => 360, 'affiliate_profit_sen' => 50]]]);
        $this->getJson("/api/event-promos/{$promo->id}")->assertJsonPath('redemptions.0.order_number', 'PG-ONE')->assertJsonPath('redemptions.0.kept_sen', 406);
    }

    public function test_the_list_costs_the_same_queries_for_one_promo_or_many(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/event-promos')->assertOk();

            return count(DB::getQueryLog());
        };
        $this->eventPromo($this->brand);
        $one = $count();
        foreach (['TWO', 'THREE', 'FOUR'] as $code) {
            $this->eventPromo($this->brand, ['code' => $code]);
        }

        $this->assertSame($one, $count());
    }

    public function test_the_preview_shows_the_affiliates_loss_and_our_margin_floor(): void
    {
        $game = Game::query()->create(['name' => 'MLBB', 'slug' => 'mlbb', 'is_active' => true]);
        $supplier = Supplier::query()->create(['name' => 'S', 'slug' => 's', 'api_config' => [], 'currency' => 'MYR']);
        Package::query()->create(['game_id' => $game->id, 'name' => '100 Diamonds', 'cost_price' => 421, 'standard_selling_price' => 500, 'is_active' => true, 'supplier_id' => $supplier->id, 'supplier_package_ref' => 'A']);

        $check = fn (Affiliate $brand, string $query) => $this->getJson("/api/event-promos/check?affiliate_id={$brand->id}&{$query}")->assertOk();

        // Sells at 556 and earns 51: 5% (27) leaves 24, 10% (55) costs 4.
        $check($this->brand, 'discount_percent=5')->assertJson(['paid_by_affiliate' => true, 'available_sen' => 30_000, 'packages' => 1, 'lowest_profit_sen' => 24])->assertJsonCount(0, 'losing');
        $check($this->brand, 'discount_percent=10')->assertJsonCount(1, 'losing')->assertJsonPath('losing.0.affiliate_profit_sen', -4)->assertJsonPath('losing.0.price_sen', 556);
        $check($this->brand, 'discount_percent=10&min_order_sen=600')->assertJson(['packages' => 0, 'below_minimum' => 1]);

        $check(Affiliate::primary(), 'discount_percent=15')->assertJson(['paid_by_affiliate' => false, 'available_sen' => null])->assertJsonCount(1, 'refused')->assertJsonCount(0, 'losing');
        $check(Affiliate::primary(), 'discount_percent=5')->assertJsonCount(0, 'refused');
    }

    public function test_a_brand_with_no_live_shop_has_no_link_to_share(): void
    {
        $promo = $this->eventPromo($this->brand);
        AffiliateDomain::withoutAffiliateScope()->where('affiliate_id', $this->brand->id)->delete();

        $this->getJson("/api/event-promos/{$promo->id}")->assertOk()->assertJsonPath('share_url', null);
    }

    public function test_the_portal_shows_its_own_promos_and_never_our_profit(): void
    {
        $this->deliveredOrder($this->eventPromo($this->brand));
        $this->eventPromo(Affiliate::primary(), ['code' => 'OURS']);
        $user = AffiliateUser::query()->create(['owner_type' => 'affiliate', 'owner_id' => $this->brand->id, 'name' => 'Staff', 'email' => 'staff@acme.test', 'password' => 'secret-password', 'is_active' => true]);
        $this->app['auth']->forgetGuards();
        $headers = ['Authorization' => 'Bearer '.$user->createToken('affiliate')->plainTextToken];

        $response = $this->getJson('/api/affiliate/event-promos', $headers)->assertOk()
            ->assertJson(['available_sen' => 30_050 - 2594, 'held_sen' => 2594])
            ->assertJsonCount(1, 'promos')
            ->assertJson(['promos' => [['code' => 'XMAS5', 'status' => 'live', 'used_sen' => 406, 'orders' => 1, 'earned_sen' => 50]]]);
        $this->assertStringNotContainsString('platform', $response->getContent());

        $this->getJson('/api/affiliate/withdrawals', $headers)->assertOk()->assertJsonPath('payout.held_for_promos_sen', 2594);
    }

    public function test_the_statement_shows_the_commission_before_the_discount_then_the_discount(): void
    {
        $promo = $this->eventPromo($this->brand);
        $whole = $this->deliveredOrder($promo);
        $partial = $this->deliveredOrder($promo, 'PG-TWO');
        // A quarter came back to the customer: the affiliate gave away 306.
        PromoCodeRedemption::query()->where('order_id', $partial->id)->update(['status' => 'restored', 'restored_sen' => 100]);
        Carbon::setTestNow('2027-01-02 04:00:00');
        $service = app(AffiliateStatementService::class);

        $december = $service->figures($this->brand, '2026-12');
        $this->assertSame(100 + 406 + 306, $december['by_rate'][0]['commission_sen']);
        $this->assertSame(-(406 + 306), $december['promo_discounts_sen']);
        $this->assertSame(100, $december['commission_sen']);
        $this->assertStringContainsString('Promo discounts you paid for', $service->html($this->brand, '2026-12'));
        $this->assertStringContainsString('delivered, less the promo discounts your balance paid for. The', $service->html($this->brand, '2026-12'));
        $this->assertStringContainsString(',0.50,4.06,', $service->csv($this->brand, '2026-12'));

        // Money returned in January must not rewrite December.
        app(CampaignService::class)->reopen($whole->id);
        app(CampaignService::class)->restore($whole->id);
        $this->assertSame($december['by_rate'], $service->figures($this->brand, '2026-12')['by_rate']);
    }

    public function test_a_statement_without_a_promo_has_no_discount_line(): void
    {
        Carbon::setTestNow('2027-01-02 04:00:00');

        $html = app(AffiliateStatementService::class)->html($this->brand, '2026-12');
        $this->assertStringNotContainsString('Promo discounts', $html);
        $this->assertStringContainsString('the order is delivered. The order list', $html);
        $this->assertStringNotContainsString('@endif', $html);
    }
}
