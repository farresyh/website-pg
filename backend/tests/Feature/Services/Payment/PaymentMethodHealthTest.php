<?php

namespace Tests\Feature\Services\Payment;

use App\Models\AdminUser;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\RegionSetting;
use App\Services\Backup\BackupFailureAlerter;
use App\Services\Payment\PaymentMethodHealth;
use App\Services\Payment\PaymentSurface;
use App\Support\MalaysiaTime;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/** ADR-154 2026-12-27 addendum: a foreign method that can't start a payment hides itself, and comes back by itself. */
class PaymentMethodHealthTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, string> HitPay method code => what is wrong with it ('502' or 'no answer'). */
    private array $broken = [];

    /** @var list<array{string, string, string}> [method, currency, amount] asked of HitPay */
    private array $asked = [];

    private MockInterface $alerter;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.hitpay.api_key' => 'key-123']);
        $this->alerter = Mockery::spy(BackupFailureAlerter::class);
        $this->app->instance(BackupFailureAlerter::class, $this->alerter);
        PaymentMethod::query()->delete();
        $this->method('qrph_a', 'QR Ph', 'PHP', ['qr_lifetime_seconds' => 300, 'payable_minutes' => 6, 'min_order_minor' => 2000]);
        $this->method('gcash_a', 'GCash', 'PHP');
        RegionSetting::query()->whereKey('PH')->update(['quote_source' => 'hitpay_probe']);

        Http::fake(function (HttpRequest $request) {
            if ($request->method() === 'DELETE') {
                return Http::response(['message' => 'deleted']);
            }
            $code = $request['payment_methods'][0];
            $this->asked[] = [$code, $request['currency'], $request['amount']];

            return match ($this->broken[$code] ?? null) {
                '502' => Http::response(['message' => 'Bad gateway'], 502),
                'no answer' => throw new ConnectionException('timed out'),
                default => Http::response([
                    'id' => "test-{$code}", 'status' => 'pending', 'amount' => $request['amount'], 'currency' => $request['currency'],
                    'qr_code_data' => ['qr_code' => '000201...'], 'direct_link' => ['direct_link_url' => 'https://gcash.example/pay'],
                ], 201),
            };
        });
    }

    private function method(string $channel, string $label, string $currency, array $overrides = []): PaymentMethod
    {
        return PaymentMethod::query()->create(array_merge([
            'channel_code' => $channel, 'method_key' => $channel, 'label' => $label, 'category' => 'ewallet', 'gateway' => 'hitpay',
            'currency' => $currency, 'is_active' => true, 'percentage_rate' => 1, 'flat_fee_minor' => 0, 'offered_storefront' => true,
        ], $overrides));
    }

    private function runAt(string $myt): void
    {
        $now = CarbonImmutable::parse($myt, MalaysiaTime::TIMEZONE);
        $this->travelTo($now);
        app(PaymentMethodHealth::class)->run($now);
    }

    /** @return list<string> what a Philippine customer is offered */
    private function offered(): array
    {
        return PaymentMethod::query()->offered(PaymentSurface::Storefront, 'PHP')->orderBy('label')->pluck('label')->sort()->values()->all();
    }

    private function asks(string $code): int
    {
        return count(array_filter($this->asked, fn (array $a) => $a[0] === $code));
    }

    public function test_each_method_is_checked_once_a_day_as_a_customer_would_pay_and_the_request_is_removed(): void
    {
        foreach (['2026-12-28 06:05', '2026-12-28 06:20', '2026-12-28 14:05', '2026-12-29 05:50'] as $at) {
            $this->runAt($at);
        }
        $this->assertSame([['qrph_netbank', 'PHP', '100.00'], ['gcash', 'PHP', '100.00']], $this->asked);
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/test-gcash'));

        $this->runAt('2026-12-29 06:05');

        $this->assertCount(4, $this->asked);
        $this->alerter->shouldNotHaveReceived('alert');
    }

    public function test_a_method_that_fails_twice_hides_alone_and_comes_back_by_itself(): void
    {
        $this->broken = ['qrph_netbank' => '502'];
        $this->runAt('2026-12-28 06:05');
        $this->assertSame(['GCash', 'QR Ph'], $this->offered(), 'one failure hides nothing');

        $this->runAt('2026-12-28 06:20');

        $this->assertSame(['GCash'], $this->offered());
        $this->assertFalse(PaymentMethod::query()->chargeableForChannel('qrph_a', PaymentSurface::Storefront, 'PHP')->exists());
        $this->assertTrue(PaymentMethod::query()->forChannel('qrph_a')->sole()->is_active, "the founder's switch is not touched");
        $this->alerter->shouldHaveReceived('alert')->once()->withArgs(fn ($context, $message) => str_contains($context, 'QR Ph is down') && str_contains($message, 'GCash'));
        $this->assertSame(1, $this->asks('gcash'), 'a working method is not checked again');

        $this->runAt('2026-12-28 06:35');
        $this->broken = [];
        $this->runAt('2026-12-28 06:50');

        $this->assertSame(['GCash', 'QR Ph'], $this->offered());
        $this->alerter->shouldHaveReceived('alert')->twice();
    }

    public function test_no_answer_from_the_gateway_counts_as_a_failure_and_the_other_methods_are_still_checked(): void
    {
        $this->broken = ['qrph_netbank' => 'no answer'];

        $this->runAt('2026-12-28 06:05');
        $this->runAt('2026-12-28 06:20');

        $this->assertSame(['GCash'], $this->offered());
        $this->assertSame(1, $this->asks('gcash'));
    }

    public function test_with_every_method_down_the_alert_says_customers_cannot_pay(): void
    {
        $this->broken = ['qrph_netbank' => '502', 'gcash' => '502'];
        $this->runAt('2026-12-28 06:05');
        $this->runAt('2026-12-28 06:20');

        $this->assertSame([], $this->offered());
        $this->alerter->shouldHaveReceived('alert')->withArgs(fn ($context, $message) => str_contains($message, 'cannot pay now'));
    }

    public function test_a_customer_who_could_not_pay_brings_the_check_forward(): void
    {
        $this->runAt('2026-12-28 06:05');
        $this->broken = ['qrph_netbank' => '502'];
        $this->travelTo(CarbonImmutable::parse('2026-12-28 20:00', MalaysiaTime::TIMEZONE));
        Order::factory()->create(['channel_code' => 'qrph_a', 'payment_ref' => null, 'payment_status' => 'pending']);

        $this->runAt('2026-12-28 20:05');

        $this->assertSame(['GCash'], $this->offered(), "the customer's failure and the check's are two");
        $this->assertSame(1, $this->asks('gcash'));
    }

    public function test_one_customers_own_problem_hides_nothing(): void
    {
        $this->runAt('2026-12-28 06:05');
        $this->travelTo(CarbonImmutable::parse('2026-12-28 20:00', MalaysiaTime::TIMEZONE));
        Order::factory()->create(['channel_code' => 'qrph_a', 'payment_ref' => null, 'payment_status' => 'pending']);

        $this->runAt('2026-12-28 20:05');
        $this->runAt('2026-12-28 20:20');

        $this->assertSame(['GCash', 'QR Ph'], $this->offered());
        $this->assertSame(2, $this->asks('qrph_netbank'), 'the one failure asks for one check');
    }

    public function test_a_method_switched_off_a_region_off_and_malaysia_are_not_checked(): void
    {
        PaymentMethod::query()->forChannel('qrph_a')->update(['is_active' => false]);
        $this->method('tng_a', 'TnG', 'MYR');
        $this->method('paynow_a', 'PayNow', 'SGD');

        $this->runAt('2026-12-28 06:05');

        $this->assertSame(['gcash'], array_column($this->asked, 0));
    }

    public function test_the_middleware_test_restores_a_foreign_method_and_never_hides_a_malaysian_one(): void
    {
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));
        $qrph = PaymentMethod::query()->forChannel('qrph_a')->sole();
        $qrph->update(['down_since' => now(), 'failed_checks' => 5]);
        $this->getJson('/api/catalog/payment-methods?surface=storefront')->assertOk();

        $this->postJson("/api/middleware/payment-methods/{$qrph->id}/test")->assertOk()
            ->assertJsonPath('last_test_result', 'success')->assertJsonPath('down_since', null);

        $this->broken = ['touch_n_go' => '502'];
        $tng = $this->method('tng_a', 'TnG', 'MYR');
        foreach (range(1, 3) as $_) {
            $this->postJson("/api/middleware/payment-methods/{$tng->id}/test")->assertOk()->assertJsonPath('down_since', null);
        }
        $this->assertContains(['touch_n_go', 'MYR', '1.00'], $this->asked);
    }
}
