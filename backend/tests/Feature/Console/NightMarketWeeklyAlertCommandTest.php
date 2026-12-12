<?php

namespace Tests\Feature\Console;

use App\Models\AdminUser;
use App\Models\Order;
use App\Models\PlatformSettings;
use App\Services\Order\PaymentStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** ADR-141 decision 18: Monday's email when the weekend's Night Market saving passed the threshold. */
class NightMarketWeeklyAlertCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.resend.api_key' => 're_test_key', 'services.resend.base_url' => 'http://mail.test']);
        Http::fake(['mail.test/*' => Http::response(['success' => true])]);
        AdminUser::factory()->create(['email' => 'boss@example.test', 'is_active' => true]);
        PlatformSettings::current()->update(['night_market_alert_saving_sen' => 1000]);

        // Monday 30 Nov 08:00 Malaysia: the window of Friday 27 Nov 20:00 → Monday 00:00 just closed.
        $this->travelTo(Carbon::parse('2026-11-30 08:00:00', 'Asia/Kuala_Lumpur'));
    }

    private function nightMarketOrder(int $savingSen, string $createdAtMyt, array $overrides = []): Order
    {
        return Order::factory()->create(array_merge([
            'pricing_basis' => 'night-market',
            'selling_price' => 2000,
            'normal_selling_price' => 2000 + $savingSen,
            'platform_profit' => 50,
            'created_at' => Carbon::parse($createdAtMyt, 'Asia/Kuala_Lumpur')->utc(),
        ], $overrides));
    }

    private function sentBody(): string
    {
        $bodies = [];
        Http::assertSent(function (Request $request) use (&$bodies) {
            $bodies[] = (string) ($request['html'] ?? '').' '.(string) ($request['subject'] ?? '');

            return true;
        });

        return implode("\n", $bodies);
    }

    public function test_it_emails_when_the_weekends_saving_passes_the_threshold(): void
    {
        $this->nightMarketOrder(600, '2026-11-27 20:05:00', ['customer_email' => 'a@example.com']);
        $this->nightMarketOrder(500, '2026-11-29 23:50:00', ['customer_email' => 'A@example.com']);
        // Outside the window, unpaid, a test, another basis: none count.
        $this->nightMarketOrder(9000, '2026-11-27 19:59:00');
        $this->nightMarketOrder(9000, '2026-11-30 00:00:00');
        $this->nightMarketOrder(9000, '2026-11-28 12:00:00', ['payment_status' => PaymentStatus::Pending]);
        $this->nightMarketOrder(9000, '2026-11-28 12:00:00', ['is_test' => true]);
        $this->nightMarketOrder(9000, '2026-11-28 12:00:00', ['pricing_basis' => 'member']);

        $this->artisan('app:night-market-weekly-alert')->assertSuccessful();

        Http::assertSentCount(1);
        $body = $this->sentBody();
        $this->assertStringContainsString('RM11.00', $body);
        $this->assertStringContainsString('Paid orders: 2, from 1 customers.', $body);
        $this->assertStringContainsString('Night Market keeps selling', $body);
    }

    public function test_under_the_threshold_sends_nothing(): void
    {
        $this->nightMarketOrder(1000, '2026-11-28 12:00:00');

        $this->artisan('app:night-market-weekly-alert')->assertSuccessful();

        Http::assertNothingSent();
    }
}
