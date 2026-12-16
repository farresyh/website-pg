<?php

namespace Tests\Feature\Mail;

use App\Models\Affiliate;
use App\Models\AffiliateDomain;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Order;
use App\Models\OrderPaymentReceipt;
use App\Models\PlatformSettings;
use App\Services\Mail\TransactionalMailer;
use App\Services\Membership\MembershipWhatsAppReminders;
use App\Services\Notification\OrderPaymentReceiptMessage;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\PaymentStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Markdown;
use Tests\TestCase;

/**
 * ADR-116 2026-12-13 addendum (PRD §16 item 224): a brand email links to the
 * brand only when it is sent from the brand's own domain. Ownership does not
 * matter: an owned brand on its own domain (OhahaStore, SabiqMarket) gets
 * plain text, in every brand email, not only the order receipt.
 */
class BrandEmailLinksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.storefront.url' => 'https://pekangame.com',
            'services.resend.from_email' => 'noreply@PekanGame.com',
            'services.openwa.cs_phone' => '+60 11-4301 3150',
        ]);
    }

    private function brand(string $hostname, bool $owned = true): Affiliate
    {
        $brand = Affiliate::query()->create(['business_name' => 'Brand '.$hostname, 'markup_pct' => 0, 'status' => 'active', 'is_owned' => $owned, 'membership_enabled' => true]);
        AffiliateDomain::query()->create(['affiliate_id' => $brand->id, 'hostname' => $hostname, 'status' => 'active']);

        return $brand;
    }

    private function render(string $view, array $data): string
    {
        return app(Markdown::class)->render($view, $data)->toHtml();
    }

    /** @return list<string> every href in the email */
    private function hrefs(string $html): array
    {
        preg_match_all('/href="([^"]*)"/', $html, $m);

        return $m[1];
    }

    public function test_links_follow_the_sending_domain_not_ownership(): void
    {
        $mailer = app(TransactionalMailer::class);

        $this->assertTrue($mailer->brandingFor($this->primaryAffiliate())['links']);
        $this->assertTrue($mailer->brandingFor(null)['links']);
        $this->assertTrue($mailer->brandingFor($this->brand('shop.pekangame.com', owned: false))['links']);
        $this->assertFalse($mailer->brandingFor($this->brand('sabiqmarket.com'))['links'], 'owned, but not on our sending domain');
        $this->assertFalse($mailer->brandingFor($this->brand('notpekangame.com'))['links'], 'a suffix is not a subdomain');
    }

    public function test_an_owned_brand_on_its_own_domain_gets_no_link_in_any_brand_email(): void
    {
        PlatformSettings::current()->update(['membership_enabled' => true, 'membership_whatsapp_reminders_enabled' => true]);
        $brand = $this->brand('sabiqmarket.com');
        $branding = app(TransactionalMailer::class)->brandingFor($brand);
        $plan = MembershipPlan::query()->where('name', 'Tier 1')->firstOrFail();
        $membership = Membership::query()->create([
            'affiliate_id' => $brand->id, 'email' => 'member@example.com', 'membership_plan_id' => $plan->id, 'status' => 'active',
            'cycle_started_at' => now(), 'quota_remaining_minor' => $plan->quota_sen, 'expires_at' => now()->addDays(3), 'whatsapp_opt_in_code' => 'AB12CD',
        ]);
        $optIn = app(MembershipWhatsAppReminders::class)->optInFor($membership, $branding['links']);

        $this->assertSame(['whatsappPhone' => '+60 11-4301 3150', 'whatsappText' => 'MEMBER REMIND ON sabiqmarket.com AB12CD'], $optIn);

        $receiptHtml = $this->render('emails.membership-receipt', ['tier' => 'Tier 1', 'opening' => 'Active.', 'amountLine' => 'RM19.90', 'expires' => 'Mon', ...$optIn, ...$branding]);
        $this->assertSame([], $this->hrefs($receiptHtml));
        $this->assertStringContainsString('open the '.$branding['storeName'].' website and go to Membership', $receiptHtml);
        $this->assertStringContainsString('MEMBER REMIND ON sabiqmarket.com AB12CD', $receiptHtml);

        $reminderHtml = $this->render('emails.membership-reminder', ['tier' => 'Tier 1', 'before' => true, 'endsOn' => 'Mon', 'fee' => 'RM19.90', 'renewUrl' => null, ...$optIn, ...$branding]);
        $this->assertSame([], $this->hrefs($reminderHtml));
        $this->assertStringContainsString('To renew, open the', $reminderHtml);

        $this->assertSame([], $this->hrefs($this->render('emails.membership-otp', ['code' => '123456', ...$branding])));

        // The unsubscribe link stays: it is on our own API, and a list email must carry one.
        $nightMarketHtml = $this->render('emails.night-market-open', ['openUrl' => null, 'unsubscribeUrl' => 'https://api.example.test/unsubscribe', ...$branding]);
        $this->assertSame(['https://api.example.test/unsubscribe'], $this->hrefs($nightMarketHtml));
        $this->assertStringContainsString('go to Night Market', $nightMarketHtml);

        $order = Order::query()->create([
            'placed_via' => 'storefront', 'affiliate_id' => $brand->id, 'order_number' => 'PG-LINKS1', 'customer_email' => 'buyer@example.com',
            'player_id' => '123', 'product_name' => '14 Diamonds', 'cost_price' => 100, 'standard_selling_price' => 107, 'selling_price' => 107,
            'transaction_fee' => 2, 'final_amount' => 109, 'platform_profit' => 7, 'affiliate_profit' => 0,
            'payment_status' => PaymentStatus::Paid->value, 'delivery_status' => DeliveryStatus::Delivered->value,
        ]);
        $receipt = OrderPaymentReceipt::query()->create(['order_id' => $order->id, 'email' => 'buyer@example.com']);
        $orderHtml = $this->render('emails.order-payment-receipt', OrderPaymentReceiptMessage::build($receipt, $branding)['data']);
        $this->assertSame([], $this->hrefs($orderHtml));
        $this->assertStringContainsString('WhatsApp us at +60 11-4301 3150', $orderHtml);
    }

    public function test_a_template_given_no_links_flag_shows_no_link(): void
    {
        $html = $this->render('emails.membership-otp', ['code' => '123456', 'storeName' => 'X', 'logoUrl' => null, 'storeUrl' => 'https://x.test']);

        $this->assertSame([], $this->hrefs($html));
    }
}
