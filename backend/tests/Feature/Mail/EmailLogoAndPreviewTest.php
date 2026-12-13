<?php

namespace Tests\Feature\Mail;

use App\Models\AdminUser;
use App\Models\AffiliateBranding;
use App\Models\Order;
use App\Models\OrderPaymentReceipt;
use App\Services\Mail\TransactionalMailer;
use App\Services\Media\ImageIngestService;
use App\Services\Notification\OrderPaymentReceiptMessage;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\PaymentStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * ADR-116 2026-12-06 fourth addendum: the brand logo in customer emails is
 * a PNG on a white circle, and the inbox preview line is ours, not the
 * logo's alt text.
 */
class EmailLogoAndPreviewTest extends TestCase
{
    use RefreshDatabase;

    private string $disk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->disk = config('filesystems.gallery_disk');
        Storage::fake($this->disk);
    }

    /** A transparent logo with an empty border, like the brands' own uploads. */
    private function storeLogo(string $path): void
    {
        $image = imagecreatetruecolor(200, 100);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagefilledrectangle($image, 60, 30, 140, 70, imagecolorallocate($image, 20, 20, 20));
        ob_start();
        imagewebp($image);
        Storage::disk($this->disk)->put($path, (string) ob_get_clean());
    }

    public function test_the_email_badge_is_the_logo_on_a_white_circle_with_transparent_corners(): void
    {
        $this->storeLogo('affiliate-logos/7.webp');

        $path = app(ImageIngestService::class)->emailBadge('affiliate-logos/7.webp');

        $this->assertSame('affiliate-logos/7-email.png', $path);
        $badge = imagecreatefromstring(Storage::disk($this->disk)->get($path));
        $this->assertSame([192, 192], [imagesx($badge), imagesy($badge)]);
        $alpha = fn (int $x, int $y) => (imagecolorat($badge, $x, $y) >> 24) & 0x7F;
        $this->assertSame(127, $alpha(0, 0), 'outside the circle stays transparent');
        $this->assertSame(0, $alpha(96, 8), 'inside the circle is opaque');
        $this->assertSame(0xFFFFFF, imagecolorat($badge, 96, 8) & 0xFFFFFF, 'the circle is white');
        $this->assertLessThan(0x404040, imagecolorat($badge, 96, 96) & 0xFFFFFF, 'the logo sits in the middle');
    }

    public function test_a_logo_upload_makes_its_email_rendition_and_a_removed_logo_drops_it(): void
    {
        $this->primaryAffiliate(); // the admin logo route resolves the primary brand
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));

        $this->post('/api/settings/branding/logo', ['image' => UploadedFile::fake()->image('logo.png', 900, 300)])->assertOk();

        $branding = AffiliateBranding::withoutAffiliateScope()->where('affiliate_id', $this->primaryAffiliate()->id)->sole();
        $this->assertSame("affiliate-logos/{$branding->affiliate_id}-email.png", $branding->email_logo_path);
        Storage::disk($this->disk)->assertExists($branding->email_logo_path);
        $this->assertStringContainsString('-email.png', (string) app(TransactionalMailer::class)->brandingFor($this->primaryAffiliate())['logoUrl']);

        $this->deleteJson('/api/settings/branding/logo')->assertOk();
        $this->assertNull($branding->fresh()->email_logo_url);
    }

    public function test_the_command_makes_missing_renditions_only_and_can_run_again(): void
    {
        $this->storeLogo('affiliate-logos/1.webp');
        $branding = AffiliateBranding::withoutAffiliateScope()->create(['affiliate_id' => $this->primaryAffiliate()->id, 'store_name' => 'PekanGame', 'logo_path' => 'affiliate-logos/1.webp']);
        $before = $branding->fresh()->updated_at;

        $this->artisan('app:generate-email-logos')->assertSuccessful()->expectsOutputToContain('1 logo(s) processed');
        $this->artisan('app:generate-email-logos')->assertSuccessful()->expectsOutputToContain('0 logo(s) processed');

        $this->assertSame('affiliate-logos/1-email.png', $branding->fresh()->email_logo_path);
        $this->assertTrue($before->equalTo($branding->fresh()->updated_at), 'the storefront logo keeps its ?v=');
    }

    public function test_the_receipt_preview_line_is_ours_and_the_logo_alt_is_the_brand_alone(): void
    {
        $order = Order::query()->create([
            'placed_via' => 'storefront', 'affiliate_id' => $this->primaryAffiliate()->id, 'order_number' => 'PG-PREVIEW1',
            'customer_email' => 'buyer@example.com', 'player_id' => '123', 'product_name' => '14 Diamonds',
            'cost_price' => 100, 'standard_selling_price' => 107, 'selling_price' => 107, 'transaction_fee' => 2, 'final_amount' => 109,
            'platform_profit' => 7, 'affiliate_profit' => 0, 'payment_status' => PaymentStatus::Paid->value, 'delivery_status' => DeliveryStatus::Delivered->value,
        ]);
        $receipt = OrderPaymentReceipt::query()->create(['order_id' => $order->id, 'email' => 'buyer@example.com']);
        $data = OrderPaymentReceiptMessage::build($receipt, ['storeName' => 'SabiqMarket', 'logoUrl' => 'https://cdn.test/6-email.png', 'storeUrl' => 'https://sabiqmarket.com', 'links' => false])['data'];

        $html = app(Markdown::class)->render('emails.order-payment-receipt', $data)->toHtml();
        $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(preg_replace('/<(style|head)\b.*?<\/\1>/s', '', $html)), ENT_QUOTES)));

        $this->assertStringStartsWith('RM1.09 paid for order PG-PREVIEW1. Thanks for your order.', $text);
        $this->assertStringContainsString('alt="SabiqMarket"', $html);
        $this->assertStringNotContainsString('Logo"', $html);
    }
}
