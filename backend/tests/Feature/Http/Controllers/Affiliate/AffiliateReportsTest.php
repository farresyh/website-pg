<?php

namespace Tests\Feature\Http\Controllers\Affiliate;

use App\Models\Affiliate;
use App\Models\AffiliateUser;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Services\Ledger\LedgerService;
use App\Support\MalaysiaTime;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * ADR-149: the affiliate portal Reports page. One endpoint, scoped to the
 * token's affiliate, returning only whitelisted fields; customer segments
 * computed on the brand's own orders.
 */
class AffiliateReportsTest extends TestCase
{
    use RefreshDatabase;

    private const FORBIDDEN_KEYS = ['platform_profit', 'margin_pct', 'market_rate_orders', 'reseller_rebates', 'top_reseller', 'cost_price', 'real_cost_price_sen', 'standard_selling_price', 'source_label', 'has_reseller_orders', 'affiliate_profit'];

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-20 12:00:00', MalaysiaTime::TIMEZONE));
    }

    private function affiliate(string $name, bool $owned = false): Affiliate
    {
        return Affiliate::query()->create([
            'business_name' => $name,
            'markup_pct' => $owned ? 0 : 10,
            'max_markup_pct' => 30,
            'status' => 'active',
            'is_owned' => $owned,
        ]);
    }

    private function tokenFor(Affiliate $affiliate): string
    {
        return AffiliateUser::query()->create([
            'owner_type' => 'affiliate',
            'owner_id' => $affiliate->id,
            'name' => 'Staff',
            'email' => 'staff+'.$affiliate->id.'@acme.test',
            'password' => Hash::make('secret-password'),
            'is_active' => true,
        ])->createToken('affiliate')->plainTextToken;
    }

    /** A delivered, paid order with its two order_profit ledger rows. */
    private function sale(Affiliate $affiliate, int $amount, string $email, string $paidAt = '2026-11-10 10:00:00', int $affiliateProfit = 100, int $platformProfit = 300): Order
    {
        $order = Order::factory()->forAffiliate($affiliate)->delivered()->create([
            'final_amount' => $amount,
            'customer_email' => $email,
            'customer_name' => 'Name at '.$affiliate->business_name,
            'paid_at' => CarbonImmutable::parse($paidAt, MalaysiaTime::TIMEZONE)->utc(),
        ]);
        $ledger = app(LedgerService::class);
        $ledger->credit('platform', null, $platformProfit, 'order_profit', 'order', $order->id);
        if ($affiliateProfit > 0) {
            $ledger->credit('affiliate', $affiliate->id, $affiliateProfit, 'order_profit', 'order', $order->id);
        }

        return $order;
    }

    private function report(Affiliate $affiliate, string $query = 'from=2026-11-01&to=2026-11-20'): TestResponse
    {
        return $this->withToken($this->tokenFor($affiliate))->getJson('/api/affiliate/reports?'.$query);
    }

    /** @param  array<mixed>  $data */
    private function keysOf(array $data): array
    {
        $keys = [];
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $keys[] = $key;
            }
            if (is_array($value)) {
                $keys = [...$keys, ...$this->keysOf($value)];
            }
        }

        return $keys;
    }

    public function test_it_rejects_an_unauthenticated_request(): void
    {
        $this->getJson('/api/affiliate/reports')->assertUnauthorized();
    }

    public function test_summary_counts_only_the_callers_brand(): void
    {
        $mine = $this->affiliate('Mine');
        $other = $this->affiliate('Other');
        $this->sale($mine, 1000, 'a@x.test');
        $this->sale($mine, 3000, 'b@x.test');
        $this->sale($other, 9000, 'c@x.test', affiliateProfit: 700);

        $this->report($mine)->assertOk()
            ->assertJsonPath('summary.sales', 4000)
            ->assertJsonPath('summary.orders', 2)
            ->assertJsonPath('summary.avg_order_value', 2000)
            ->assertJsonPath('summary.earnings', 200)
            ->assertJsonPath('summary.customers', 2)
            ->assertJsonPath('outcome.total', 2)
            ->assertJsonPath('games.0.sales', 4000)
            ->assertJsonPath('games.0.earnings', 200);
    }

    public function test_no_platform_figure_appears_anywhere_in_the_response(): void
    {
        $mine = $this->affiliate('Mine');
        $this->sale($mine, 1000, 'a@x.test');
        $this->sale($mine, 1000, 'a@x.test', '2026-10-10 10:00:00');

        $json = $this->report($mine, 'from=2026-11-01&to=2026-11-20&compare=month_to_date')->assertOk()->json();

        $this->assertNotNull($json['summary']['compare']);
        $this->assertSame([], array_values(array_intersect(self::FORBIDDEN_KEYS, $this->keysOf($json))));
    }

    public function test_an_owned_brand_gets_null_earnings_everywhere(): void
    {
        $owned = $this->affiliate('Ours', owned: true);
        $this->sale($owned, 1000, 'a@x.test', affiliateProfit: 0);
        $this->sale($owned, 1000, 'a@x.test', '2026-10-10 10:00:00', affiliateProfit: 0);

        $this->report($owned, 'from=2026-11-01&to=2026-11-20&compare=month_to_date')->assertOk()
            ->assertJsonPath('summary.earnings', null)
            ->assertJsonPath('summary.compare.changes.earnings', null)
            ->assertJsonPath('games.0.earnings', null)
            ->assertJsonPath('products.0.earnings', null);
    }

    public function test_customer_segments_use_only_the_brands_own_orders(): void
    {
        $mine = $this->affiliate('Mine');
        $other = $this->affiliate('Other');
        // 20+ orders elsewhere make this customer Frequent platform-wide.
        foreach (range(1, 20) as $i) {
            $this->sale($other, 500, 'shared@x.test', '2026-11-0'.(1 + $i % 9).' 09:00:00');
        }
        $this->sale($mine, 1000, 'shared@x.test', '2026-11-15 10:00:00');

        $response = $this->report($mine)->assertOk()
            ->assertJsonCount(1, 'customers.top')
            ->assertJsonPath('customers.top.0.customer_email', 'shared@x.test')
            ->assertJsonPath('customers.top.0.orders_count', 1)
            ->assertJsonPath('customers.top.0.customer_name', 'Name at Mine')
            ->assertJsonPath('customers.top.0.segment', 'new')
            ->assertJsonPath('summary.repeat_customer_pct', 0);

        $this->assertSame(1, $response->json('customers.segments.new'));
        $this->assertSame(0, $response->json('customers.segments.frequent'));
    }

    public function test_new_and_returning_customers_split_on_the_brands_first_order(): void
    {
        $mine = $this->affiliate('Mine');
        $this->sale($mine, 1000, 'old@x.test', '2026-09-01 10:00:00');
        $this->sale($mine, 1000, 'old@x.test', '2026-11-05 10:00:00');
        $this->sale($mine, 1000, 'fresh@x.test', '2026-11-06 10:00:00');

        $this->report($mine)->assertOk()
            ->assertJsonPath('customers.new_customers', 1)
            ->assertJsonPath('customers.returning_customers', 1)
            ->assertJsonPath('summary.repeat_customer_pct', 50);
    }

    public function test_compare_is_null_for_all_time(): void
    {
        $mine = $this->affiliate('Mine');
        $this->sale($mine, 1000, 'a@x.test');

        $this->report($mine, 'compare=previous')->assertOk()
            ->assertJsonPath('summary.compare', null);
    }

    public function test_compare_gives_the_change_per_kpi(): void
    {
        $mine = $this->affiliate('Mine');
        $this->sale($mine, 2000, 'a@x.test', '2026-11-10 10:00:00');
        $this->sale($mine, 1000, 'a@x.test', '2026-10-10 10:00:00');

        $this->report($mine, 'from=2026-11-01&to=2026-11-20&compare=month_to_date')->assertOk()
            ->assertJsonPath('summary.compare.previous_range.from', '2026-10-01')
            ->assertJsonPath('summary.compare.changes.sales.direction', 'up')
            ->assertJsonPath('summary.compare.changes.sales.pct', 100)
            ->assertJsonPath('summary.compare.changes.customers.direction', 'flat');
    }

    public function test_a_bad_date_is_a_422(): void
    {
        $this->report($this->affiliate('Mine'), 'from=0002-10-01')->assertUnprocessable();
    }

    public function test_dashboard_sales_this_month_equal_the_reports_summary(): void
    {
        $mine = $this->affiliate('Mine');
        $this->sale($mine, 1500, 'a@x.test', '2026-11-03 10:00:00');
        $this->sale($mine, 2500, 'b@x.test', '2026-11-20 09:00:00');
        $this->sale($mine, 9999, 'c@x.test', '2026-10-31 23:00:00');
        $token = $this->tokenFor($mine);

        $dashboard = $this->withToken($token)->getJson('/api/affiliate/dashboard')->assertOk();
        $report = $this->withToken($token)->getJson('/api/affiliate/reports?from=2026-11-01&to=2026-11-20')->assertOk();

        $this->assertSame(4000, $dashboard->json('this_month.sales'));
        $this->assertSame($report->json('summary.sales'), $dashboard->json('this_month.sales'));
        $this->assertSame($report->json('summary.orders'), $dashboard->json('this_month.orders'));
        $this->assertSame(1, $dashboard->json('today.orders'));
    }

    /** ADR-001 + ADR-022 2026-12-11 PayLater addendum, decision 10: one row per category, named by the backend, never which e-wallet. */
    public function test_payment_methods_are_one_row_per_category_named_by_the_backend(): void
    {
        PaymentMethod::query()->create(['channel_code' => 'tng_b', 'method_key' => 'tng', 'label' => "Touch 'n Go eWallet", 'category' => 'ewallet', 'gateway' => 'curlec']);
        PaymentMethod::query()->create(['channel_code' => 'grab_b', 'method_key' => 'grabpay', 'label' => 'GrabPay', 'category' => 'ewallet', 'gateway' => 'curlec']);
        $mine = $this->affiliate('Mine');
        $this->sale($mine, 1000, 'a@x.test')->update(['payment_method' => 'ewallet', 'channel_code' => 'tng_b']);
        $this->sale($mine, 3000, 'b@x.test')->update(['payment_method' => 'ewallet', 'channel_code' => 'grab_b']);

        $methods = $this->report($mine)->assertOk()->json('payment_methods');

        $this->assertCount(1, $methods);
        $this->assertSame('e-Wallet', $methods[0]['payment_method_label']);
        $this->assertSame(2, $methods[0]['orders']);
        $this->assertStringNotContainsString('GrabPay', json_encode($methods));
    }
}
