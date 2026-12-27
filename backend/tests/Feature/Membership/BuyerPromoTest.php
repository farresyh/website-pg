<?php

namespace Tests\Feature\Membership;

use App\Models\Affiliate;
use App\Models\CustomerNotification;
use App\Models\Game;
use App\Models\MembershipPlan;
use App\Models\Order;
use App\Models\OrderPaymentReceipt;
use App\Models\Package;
use App\Models\PlatformSettings;
use App\Models\Supplier;
use App\Models\WhatsappContact;
use App\Services\Membership\BuyerPromo;
use App\Services\Notification\CustomerNotificationService;
use App\Services\Notification\OrderPaymentReceiptMessage;
use App\Services\Notification\WhatsAppRecipient;
use App\Services\Order\CustomerOrderPayload;
use App\Services\Order\PaymentStatus;
use App\Services\Pricing\PricingBasis;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\OffersMembershipPayment;
use Tests\Concerns\ReadsCustomerPhone;
use Tests\TestCase;

/** ADR-055 2026-12-08 addendum (PRD §16 item 150): Membership and Night Market shown to a Standard-price buyer. */
class BuyerPromoTest extends TestCase
{
    use OffersMembershipPayment;
    use ReadsCustomerPhone;
    use RefreshDatabase;

    private Game $game;

    private Package $package;

    protected function setUp(): void
    {
        parent::setUp();
        $this->offerMembershipPayment();

        // Tuesday 10:00 Malaysia: Night Market closed, opens Friday 20:00.
        $this->travelTo(CarbonImmutable::parse('2026-12-08 10:00:00', 'Asia/Kuala_Lumpur'));

        PlatformSettings::current()->update(['membership_enabled' => true, 'night_market_enabled' => true]);
        $this->primaryAffiliate()->update(['night_market_enabled' => true]);

        $supplier = Supplier::query()->create(['slug' => 'digiflazz', 'name' => 'Digiflazz', 'api_config' => [], 'currency' => 'IDR']);
        $this->game = Game::query()->create(['name' => 'Mobile Legends', 'slug' => 'mlbb', 'is_active' => true]);
        $this->package = Package::query()->create([
            'game_id' => $this->game->id, 'name' => '86 Diamonds', 'cost_price' => 2000, 'standard_selling_price' => 2300,
            'markup_percent' => 15, 'is_active' => true, 'supplier_id' => $supplier->id, 'supplier_package_ref' => 'ML86',
        ]);

        // Migrations seed two plans; replace them with production's.
        MembershipPlan::query()->delete();
        MembershipPlan::query()->create(['name' => 'Pass Santai', 'fee_sen' => 690, 'quota_sen' => 33500, 'discount_percent' => 50]);
        MembershipPlan::query()->create(['name' => 'Pass Sultan', 'fee_sen' => 1990, 'quota_sen' => 60500, 'discount_percent' => 70]);
    }

    private function order(array $overrides = []): Order
    {
        return Order::factory()->delivered()->create(self::readPhone(array_merge([
            'game_id' => $this->game->id,
            'package_id' => $this->package->id,
            'cost_price' => 2000,
            'standard_selling_price' => 2300,
            'selling_price' => 2300,
            'final_amount' => 2400,
            'pricing_basis' => PricingBasis::Standard,
        ], $overrides)));
    }

    private function promo(Order $order): ?array
    {
        return app(BuyerPromo::class)->forOrder($order->fresh());
    }

    public function test_a_standard_buyer_sees_the_top_tier_saving_on_this_order_and_when_night_market_opens(): void
    {
        // Sultan: markup 15% × (1 − 70%) = 4.5%, so 2000 × 1.045 = 2090; saving 210 ≥ the RM2.00 default.
        $this->assertSame([
            'membership' => [
                'plan_name' => 'Pass Sultan',
                'typical_saving_percent' => null,
                // ADR-154 2026-12-16 PR 7 addendum, point 9: the same amounts in the order's currency.
                'fee_from_money' => ['minor' => 690, 'currency' => 'MYR', 'display' => 'RM6.90'],
                'member_price_money' => ['minor' => 2090, 'currency' => 'MYR', 'display' => 'RM20.90'],
                'saving_money' => ['minor' => 210, 'currency' => 'MYR', 'display' => 'RM2.10'],
            ],
            'night_market' => ['open' => false, 'opens_at' => '2026-12-11T12:00:00.000000Z'],
        ], $this->promo($this->order()));
    }

    public function test_below_the_threshold_it_falls_back_to_the_typical_saving(): void
    {
        PlatformSettings::current()->update(['buyer_promo_min_saving_sen' => 300]);

        $member = $this->promo($this->order())['membership'];

        $this->assertNull($member['saving_money']);
        $this->assertNull($member['member_price_money']);
        // The median package (the only one): 1 − 2090/2300.
        $this->assertSame(9.1, $member['typical_saving_percent']);
    }

    public function test_a_promo_buyer_is_compared_with_what_they_actually_paid(): void
    {
        // Checkout stores the price after the promo: 2300 − 100 = 2200. A member pays 2090, saving 110.
        PlatformSettings::current()->update(['buyer_promo_min_saving_sen' => 110]);
        $order = $this->order(['selling_price' => 2200, 'final_amount' => 2300, 'promo_discount_sen' => 100]);

        $member = $this->promo($order)['membership'];

        $this->assertSame(2090, $member['member_price_money']['minor']);
        $this->assertSame(110, $member['saving_money']['minor']);

        PlatformSettings::current()->update(['buyer_promo_min_saving_sen' => 111]);
        $this->assertNull($this->promo($order)['membership']['saving_money'], 'the promo already took the rest of the saving');
    }

    public function test_the_saving_stops_at_the_plan_quota(): void
    {
        MembershipPlan::query()->where('name', 'Pass Sultan')->update(['quota_sen' => 1000]);

        // priceWithinQuota: 210 × 1000 / 2090 = 100 sen, under the threshold.
        $this->assertNull($this->promo($this->order())['membership']['saving_money']);
    }

    public function test_night_market_reads_open_inside_its_window(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-12 13:00:00', 'Asia/Kuala_Lumpur'));

        $this->assertSame(['open' => true, 'opens_at' => null], $this->promo($this->order())['night_market']);
    }

    public function test_a_game_without_member_pricing_gets_night_market_only(): void
    {
        $this->game->update(['member_pricing_enabled' => false]);

        $promo = $this->promo($this->order());

        $this->assertNull($promo['membership']);
        $this->assertNotNull($promo['night_market']);
    }

    public function test_ineligible_orders_get_nothing(): void
    {
        $cases = [
            'member price' => ['pricing_basis' => PricingBasis::Member],
            'night market price' => ['pricing_basis' => PricingBasis::NightMarket],
            'joki' => ['pricing_basis' => PricingBasis::Fixed],
            'test order' => ['is_test' => true],
            'unpaid' => ['payment_status' => PaymentStatus::Pending],
        ];

        foreach ($cases as $label => $overrides) {
            $this->assertNull($this->promo($this->order($overrides)), $label);
        }

        PlatformSettings::current()->update(['buyer_promo_enabled' => false]);
        $this->assertNull($this->promo($this->order()), 'master switch off');
    }

    /**
     * PR 7-prep B4: membership and Night Market are Malaysia's (Night Market by
     * the PR 5 addendum, point 12; the membership card until PR 7 prices it),
     * so a foreign order gets no card on its status page, receipt or WhatsApp.
     */
    public function test_a_foreign_order_gets_nothing(): void
    {
        $this->assertNull($this->promo($this->order(['region' => 'SG', 'currency' => 'SGD', 'charge_amount_minor' => 336])));
    }

    public function test_a_third_party_affiliate_brand_gets_nothing(): void
    {
        $brand = Affiliate::query()->create([
            'business_name' => 'Some Affiliate', 'markup_pct' => 0, 'status' => 'active',
            'is_owned' => false, 'membership_enabled' => true, 'night_market_enabled' => true,
        ]);

        $this->assertNull($this->promo($this->order(['affiliate_id' => $brand->id])));
    }

    public function test_the_receipt_line_prefers_the_saving_then_night_market_then_the_typical_saving(): void
    {
        $promo = app(BuyerPromo::class);
        $order = $this->order();

        $this->assertSame(
            ['title' => 'Membership', 'text' => 'A Pass Sultan member pays RM20.90 for this order, saving RM2.10.', 'url' => 'https://pekangame.space/membership'],
            $promo->receiptLine($order->fresh(), 'https://pekangame.space/'),
        );

        PlatformSettings::current()->update(['buyer_promo_min_saving_sen' => 300]);
        $this->assertSame(
            ['title' => 'Night Market', 'text' => 'Discount cards picked for you, every Friday 8pm to Sunday.', 'url' => 'https://pekangame.space/night-market'],
            $promo->receiptLine($order->fresh(), 'https://pekangame.space'),
        );

        PlatformSettings::current()->update(['night_market_enabled' => false]);
        $this->assertSame(
            ['title' => 'Membership', 'text' => 'Members save about 9.1% on a typical top-up.', 'url' => 'https://pekangame.space/membership'],
            $promo->receiptLine($order->fresh(), 'https://pekangame.space'),
        );
    }

    public function test_the_status_page_payload_carries_it_so_a_live_update_keeps_the_card(): void
    {
        $this->assertSame(210, CustomerOrderPayload::for($this->order()->fresh())['buyer_promo']['membership']['saving_money']['minor']);
        $this->assertNull(CustomerOrderPayload::for($this->order(['pricing_basis' => PricingBasis::Member])->fresh())['buyer_promo']);
    }

    public function test_the_payment_receipt_email_links_the_line(): void
    {
        $order = $this->order(['customer_phone' => null]);
        $receipt = OrderPaymentReceipt::query()->create(['order_id' => $order->id, 'email' => 'buyer@example.com', 'status' => 'queued']);

        // The message builder eager-loads `affiliate:id,is_owned` and `game:id,name`; the promo must not read those as off.
        $data = OrderPaymentReceiptMessage::build($receipt, ['storeName' => 'PekanGame', 'logoUrl' => null, 'storeUrl' => 'https://pekangame.space', 'links' => true])['data'];
        $html = app(Markdown::class)->render('emails.order-payment-receipt', $data)->toHtml();

        $this->assertStringContainsString('href="https://pekangame.space/membership"', $html);
        // Option A (founder, 2026-12-08): a panel whose link names the brand's own domain.
        $this->assertStringContainsString('See Membership on pekangame.space', $html);
        $this->assertStringContainsString('class="panel"', $html);
        $this->assertStringContainsString('saving RM2.10', $html);
    }

    public function test_the_whatsapp_receipt_carries_the_line_but_the_status_card_reply_does_not(): void
    {
        Queue::fake();
        PlatformSettings::current()->update(['whatsapp_notifications_enabled' => true]);
        WhatsappContact::query()->create(['phone' => '60123456789', 'opted_in_at' => now(), 'opt_in_source' => 'message']);
        $order = $this->order(['customer_phone' => '012-345 6789']);
        $service = app(CustomerNotificationService::class);

        $service->orderDelivered($order->id);
        $service->orderStatusCard($order->fresh(), WhatsAppRecipient::phone('60123456789'), 'm-1');

        $rows = CustomerNotification::query()->get()->keyBy('event');
        $this->assertStringContainsString("*Membership*\nA Pass Sultan member pays RM20.90 for this order, saving RM2.10.\n".config('services.storefront.url'), $rows['delivered_receipt']->message);
        $this->assertStringEndsWith(CustomerNotificationService::STOP_FOOTER, $rows['delivered_receipt']->message);
        $this->assertStringNotContainsString('/membership', $rows['status_card']->message);
    }

    public function test_the_whatsapp_switch_drops_only_the_whatsapp_line(): void
    {
        Queue::fake();
        PlatformSettings::current()->update(['whatsapp_notifications_enabled' => true, 'buyer_promo_whatsapp_enabled' => false]);
        WhatsappContact::query()->create(['phone' => '60123456789', 'opted_in_at' => now(), 'opt_in_source' => 'message']);
        $order = $this->order(['customer_phone' => '012-345 6789']);

        app(CustomerNotificationService::class)->orderDelivered($order->id);

        $this->assertStringNotContainsString('/membership', CustomerNotification::query()->sole()->message);
        $this->assertNotNull($this->promo($order), 'the status page still shows the card');
    }
}
