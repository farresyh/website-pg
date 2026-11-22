<?php

namespace Tests\Feature\Services\Fulfillment;

use App\Console\Commands\Fulfillment\ReconcilePendingDeliveriesCommand;
use App\Jobs\FulfillOrderJob;
use App\Models\Game;
use App\Models\Order;
use App\Models\OrderResendAttempt;
use App\Models\Package;
use App\Models\Reseller;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Services\Fulfillment\OrderFulfillmentService;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\PaymentStatus;
use App\Services\Supplier\SupplierAdapter;
use App\Services\Supplier\SupplierOrderRequest;
use App\Services\Supplier\SupplierOutcome;
use App\Services\Supplier\SupplierResponse;
use App\Services\Supplier\SupplierStatusCheckRequest;
use App\Services\Supplier\ValidationNotSupportedException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

/**
 * ADR-147 decisions 9-14: a confirmed "seller unavailable" Gagal fails over
 * to a sibling package, or holds through a scheduled cutoff, before the
 * order is ever written Failed.
 */
class OrderFailoverTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> product refs the fake supplier was asked for */
    private array $sent = [];

    private Supplier $digiflazz;

    private Game $game;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        // 23:30 WIB.
        $this->travelTo('2026-11-22 16:30:00');

        $this->digiflazz = Supplier::query()->create(['name' => 'Digiflazz', 'slug' => 'digiflazz', 'api_config' => [], 'currency' => 'IDR', 'is_active' => true]);
        $this->game = Game::query()->create(['name' => 'Mobile Legends', 'slug' => 'mobile-legends']);
    }

    /** @param  list<SupplierResponse>  $responses  answered in order */
    private function service(array $responses): OrderFulfillmentService
    {
        $test = $this;
        $adapter = new class($responses, $test) implements SupplierAdapter
        {
            public function __construct(private array $responses, private readonly OrderFailoverTest $test) {}

            public function createOrder(SupplierOrderRequest $request): SupplierResponse
            {
                $this->test->recordSent($request->productRef);

                return array_shift($this->responses) ?? throw new RuntimeException('no scripted response left');
            }

            public function checkBalance(): SupplierResponse
            {
                throw new RuntimeException('not used');
            }

            public function listProducts(): SupplierResponse
            {
                throw new RuntimeException('not used');
            }

            public function checkStatus(SupplierStatusCheckRequest $request): SupplierResponse
            {
                throw new RuntimeException('not used');
            }

            public function validatePlayer(string $playerId, ?string $serverId): SupplierResponse
            {
                throw new ValidationNotSupportedException('not used');
            }
        };

        $this->app->bind('supplier-adapter.digiflazz', fn () => $adapter);

        return $this->app->make(OrderFulfillmentService::class);
    }

    public function recordSent(string $ref): void
    {
        $this->sent[] = $ref;
    }

    private static function gagal(string $rc): SupplierResponse
    {
        return SupplierResponse::failure($rc, "Gagal rc {$rc}", outcomeConfirmedFailed: true);
    }

    private function package(string $ref, int $cost, array $overrides = []): Package
    {
        return Package::query()->create(array_merge([
            'game_id' => $this->game->id,
            'name' => '86 Diamonds',
            'denomination' => 86,
            'cost_price' => $cost,
            'standard_selling_price' => (int) round($cost * 1.15),
            'markup_percent' => 15,
            'is_active' => true,
            'supplier_id' => $this->digiflazz->id,
            'supplier_package_ref' => $ref,
        ], $overrides));
    }

    private function product(string $ref, int $priceSen, ?int $cutoffStart = null, ?int $cutoffEnd = null): void
    {
        SupplierProduct::query()->updateOrCreate(['supplier_id' => $this->digiflazz->id, 'external_ref' => $ref], [
            'name' => $ref,
            'price_sen' => $priceSen,
            'status_raw' => 'active',
            'cutoff_start_min' => $cutoffStart,
            'cutoff_end_min' => $cutoffEnd,
            'last_synced_at' => now(),
        ]);
    }

    private function order(Package $package, array $overrides = []): Order
    {
        return Order::query()->create(array_merge([
            'placed_via' => 'storefront',
            'affiliate_id' => $this->primaryAffiliate()->id,
            'order_number' => 'KRS-FAILOVER-'.uniqid(),
            'customer_email' => 'buyer@example.com',
            'player_id' => '123456',
            'game_id' => $this->game->id,
            'package_id' => $package->id,
            'supplier_id' => $package->supplier_id,
            'supplier_product_ref' => $package->supplier_package_ref,
            'cost_price' => $package->cost_price,
            'standard_selling_price' => $package->standard_selling_price,
            'selling_price' => 1150,
            'transaction_fee' => 10,
            'final_amount' => 1160,
            'platform_profit' => 1150 - $package->cost_price,
            'affiliate_profit' => 0,
            'payment_status' => PaymentStatus::Paid->value,
            'delivery_status' => DeliveryStatus::NotStarted->value,
        ], $overrides));
    }

    /** @return list<string> */
    private function attemptTypes(Order $order): array
    {
        return OrderResendAttempt::query()->where('order_id', $order->id)->orderBy('id')->get()
            ->map(fn (OrderResendAttempt $a) => "{$a->attempt_type}:{$a->outcome}")->all();
    }

    public function test_a_seller_unavailable_gagal_fails_over_to_the_cheapest_sibling_without_ever_failing(): void
    {
        $first = $this->package('ML86_PG1', 1000);
        $this->package('ML86_PG3', 1080);
        $sibling = $this->package('ML86_PG2', 1050);
        $order = $this->order($first, ['affiliate_profit' => 20, 'platform_profit' => 130]);

        $result = $this->service([self::gagal('66')])->fulfill($order);

        $this->assertSame(DeliveryStatus::NotStarted, $result->delivery_status);
        $this->assertNull($result->reference_number);
        $this->assertSame($sibling->id, $result->package_id);
        $this->assertSame('ML86_PG2', $result->supplier_product_ref);
        // Decision 12: cost follows the package sent, the affiliate share is
        // kept, the platform takes the difference out of its own profit.
        $this->assertSame(1050, $result->cost_price);
        $this->assertSame(20, $result->affiliate_profit);
        $this->assertSame(1150 - 1050 - 20, $result->platform_profit);
        $this->assertSame(1150, $result->selling_price);
        $this->assertSame(['initial:failed', 'failover:pending'], $this->attemptTypes($order));
        Queue::assertPushed(FulfillOrderJob::class, fn (FulfillOrderJob $job) => $job->order->id === $order->id && $job->delay === null);
    }

    public function test_the_next_attempt_sends_the_sibling_under_a_fresh_reference_and_closes_the_failover_row(): void
    {
        $first = $this->package('ML86_PG1', 1000);
        $this->package('ML86_PG2', 1050);
        $order = $this->order($first);

        $service = $this->service([self::gagal('66'), SupplierResponse::success(['supplier_ref' => 'SN-1', 'price' => 1])]);
        $refused = $service->fulfill($order);
        $delivered = $service->fulfill($refused);

        $this->assertSame(['ML86_PG1', 'ML86_PG2'], $this->sent);
        $this->assertSame(DeliveryStatus::Delivered, $delivered->delivery_status);
        $this->assertNotNull($delivered->reference_number);
        $this->assertSame(['initial:failed', 'failover:success'], $this->attemptTypes($order));
    }

    public function test_an_order_fails_over_once_and_a_second_refusal_fails_it(): void
    {
        $first = $this->package('ML86_PG1', 1000);
        $this->package('ML86_PG2', 1050);
        $this->package('ML86_PG3', 1060);
        $order = $this->order($first);

        $service = $this->service([self::gagal('66'), self::gagal('53')]);
        $failed = $service->fulfill($service->fulfill($order));

        $this->assertSame(DeliveryStatus::Failed, $failed->delivery_status);
        $this->assertSame(['initial:failed', 'failover:failed'], $this->attemptTypes($order));
        Queue::assertPushed(FulfillOrderJob::class, 1);
    }

    public function test_a_customer_input_code_never_fails_over(): void
    {
        $first = $this->package('ML86_PG1', 1000);
        $this->package('ML86_PG2', 1050);

        $result = $this->service([self::gagal('51')])->fulfill($this->order($first));

        $this->assertSame(DeliveryStatus::Failed, $result->delivery_status);
        $this->assertSame($first->id, $result->package_id);
        Queue::assertNotPushed(FulfillOrderJob::class);
    }

    public function test_a_sibling_whose_live_supplier_price_would_leave_a_storefront_loss_does_not_qualify(): void
    {
        $first = $this->package('ML86_PG1', 1000);
        // Catalog cost looks fine, but the supplier now charges more than was collected (a held rise).
        $this->package('ML86_PG2', 1100);
        $this->product('ML86_PG2', 1200);

        $result = $this->service([self::gagal('66')])->fulfill($this->order($first));

        $this->assertSame(DeliveryStatus::Failed, $result->delivery_status);
        $this->assertSame($first->id, $result->package_id);
    }

    public function test_a_storefront_failover_may_leave_exactly_zero_platform_profit(): void
    {
        $first = $this->package('ML86_PG1', 1000);
        $sibling = $this->package('ML86_PG2', 1150);

        $result = $this->service([self::gagal('66')])->fulfill($this->order($first));

        $this->assertSame($sibling->id, $result->package_id);
        $this->assertSame(0, $result->platform_profit);
    }

    public function test_a_reseller_failover_keeps_half_a_percent_of_the_selling_price(): void
    {
        $reseller = Reseller::query()->create(['business_name' => 'Acme', 'is_active' => true]);
        $first = $this->package('ML86_PG1', 1000);
        // Selling 1150: 0.5% = 6 sen (rounded up). 1145 leaves 5, 1144 leaves 6.
        $this->package('ML86_PG2', 1145);
        $ok = $this->package('ML86_PG3', 1144, ['name' => 'later']);

        $result = $this->service([self::gagal('66')])->fulfill($this->order($first, ['wallet_reseller_id' => $reseller->id, 'placed_via' => 'reseller_api']));

        $this->assertSame($ok->id, $result->package_id);
        $this->assertSame(6, $result->platform_profit);
    }

    public function test_a_sibling_inside_its_cutoff_ranks_behind_a_dearer_one_outside(): void
    {
        $first = $this->package('ML86_PG1', 1000);
        $this->package('ML86_PG2', 1010);
        $this->product('ML86_PG2', 1010, 23 * 60, 30); // 23:00–00:30 WIB, now 23:30
        $open = $this->package('ML86_PG3', 1040);

        $result = $this->service([self::gagal('66')])->fulfill($this->order($first));

        $this->assertSame($open->id, $result->package_id);
    }

    public function test_combos_joki_inactive_manual_and_other_denominations_are_never_siblings(): void
    {
        $manual = Supplier::query()->create(['name' => 'Manual', 'slug' => 'gamevion-manual', 'driver' => 'manual', 'api_config' => [], 'currency' => 'MYR', 'is_active' => true]);
        $off = Supplier::query()->create(['name' => 'Gamevion', 'slug' => 'gamevion', 'api_config' => [], 'currency' => 'MYR', 'is_active' => false]);
        $first = $this->package('ML86_PG1', 1000);
        $this->package('ML86_COMBO', 1010, ['is_combo' => true, 'supplier_id' => null, 'supplier_package_ref' => null]);
        $this->package('ML86_MANUAL', 1010, ['supplier_id' => $manual->id]);
        $this->package('ML86_OFFSUP', 1010, ['supplier_id' => $off->id]);
        $this->package('ML86_INACTIVE', 1010, ['is_active' => false]);
        $this->package('ML172', 1010, ['denomination' => 172]);

        $result = $this->service([self::gagal('66')])->fulfill($this->order($first));

        $this->assertSame(DeliveryStatus::Failed, $result->delivery_status);
    }

    public function test_an_admin_package_resend_is_never_swapped(): void
    {
        $first = $this->package('ML86_PG1', 1000);
        $this->package('ML86_PG2', 1050);

        $result = $this->service([self::gagal('66')])->fulfill($this->order($first), recordAttempt: false);

        $this->assertSame(DeliveryStatus::Failed, $result->delivery_status);
        Queue::assertNotPushed(FulfillOrderJob::class);
    }

    public function test_rc_58_with_no_sibling_holds_until_the_cutoff_ends(): void
    {
        $first = $this->package('ML86_PG1', 1000);
        $this->product('ML86_PG1', 1000, 23 * 60, 30); // ends 00:30 WIB = 17:30 UTC
        $order = $this->order($first);

        $held = $this->service([self::gagal('58'), SupplierResponse::success(['supplier_ref' => 'SN-1'])])->fulfill($order);

        $this->assertSame(DeliveryStatus::NotStarted, $held->delivery_status);
        $this->assertSame('2026-11-22 17:30:00', $held->fulfil_not_before->toDateTimeString());
        $this->assertSame(['initial:failed', 'hold:pending'], $this->attemptTypes($order));
        Queue::assertPushed(FulfillOrderJob::class, fn (FulfillOrderJob $job) => $job->delay?->toDateTimeString() === '2026-11-22 17:30:00');

        // Any entry point before the end is a no-op.
        $early = app(OrderFulfillmentService::class)->fulfill($held);
        $this->assertSame(DeliveryStatus::NotStarted, $early->delivery_status);
        $this->assertSame(['ML86_PG1'], $this->sent);

        $this->travelTo('2026-11-22 17:30:01');
        $delivered = app(OrderFulfillmentService::class)->fulfill($held);

        $this->assertSame(DeliveryStatus::Delivered, $delivered->delivery_status);
        $this->assertSame(['initial:failed', 'hold:success'], $this->attemptTypes($order));
    }

    public function test_rc_58_after_a_hold_fails_rather_than_holding_twice(): void
    {
        $first = $this->package('ML86_PG1', 1000);
        $this->product('ML86_PG1', 1000, 23 * 60, 30);
        $order = $this->order($first);

        $service = $this->service([self::gagal('58'), self::gagal('58')]);
        $held = $service->fulfill($order);
        $this->travelTo('2026-11-22 17:30:01');
        $this->product('ML86_PG1', 1000, 0, 60); // the stored window moved; still no second hold

        $this->assertSame(DeliveryStatus::Failed, $service->fulfill($held)->delivery_status);
    }

    public function test_rc_58_fails_at_once_when_the_cutoff_ends_past_the_cap_or_is_unknown(): void
    {
        $long = $this->package('ML86_PG1', 1000);
        $this->product('ML86_PG1', 1000, 23 * 60, 5 * 60); // ends 05:00 WIB, 330 minutes away
        $unknown = $this->package('ML172_PG1', 2000, ['denomination' => 172]);

        $service = $this->service([self::gagal('58'), self::gagal('58')]);

        $this->assertSame(DeliveryStatus::Failed, $service->fulfill($this->order($long))->delivery_status);
        $this->assertSame(DeliveryStatus::Failed, $service->fulfill($this->order($unknown, ['selling_price' => 2300]))->delivery_status);
        Queue::assertNotPushed(FulfillOrderJob::class);
    }

    public function test_a_zero_hold_cap_never_holds(): void
    {
        $this->digiflazz->update(['api_config' => ['hold_cap_minutes' => 0]]);
        $first = $this->package('ML86_PG1', 1000);
        $this->product('ML86_PG1', 1000, 23 * 60, 30);

        $this->assertSame(DeliveryStatus::Failed, $this->service([self::gagal('58')])->fulfill($this->order($first))->delivery_status);
    }

    public function test_a_webhook_gagal_on_a_pending_order_fails_over_and_closes_the_pending_attempt(): void
    {
        $first = $this->package('ML86_PG1', 1000);
        $sibling = $this->package('ML86_PG2', 1050);
        $order = $this->order($first);

        $service = $this->service([SupplierResponse::pending(['status' => 'Pending', 'rc' => '03'])]);
        $pending = $service->fulfill($order);
        $this->assertSame(DeliveryStatus::Pending, $pending->delivery_status);

        $result = $service->finalizePendingDelivery($pending, SupplierOutcome::Failure, null, ['rc' => '66', 'error_code' => '66', 'error_message' => 'Cut Off'], resendUnsafeWithSameReference: false, outcomeConfirmedFailed: true);

        $this->assertSame(DeliveryStatus::NotStarted, $result->delivery_status);
        $this->assertSame($sibling->id, $result->package_id);
        $this->assertSame(['initial:failed', 'failover:pending'], $this->attemptTypes($order));
        Queue::assertPushed(FulfillOrderJob::class);
    }

    public function test_an_unconfirmed_failure_on_a_pending_order_never_fails_over(): void
    {
        $first = $this->package('ML86_PG1', 1000);
        $this->package('ML86_PG2', 1050);
        $pending = $this->order($first, ['delivery_status' => DeliveryStatus::Pending->value, 'reference_number' => 'REF-1']);

        $result = $this->service([])->finalizePendingDelivery($pending, SupplierOutcome::Failure, null, ['error_code' => '66'], resendUnsafeWithSameReference: true, outcomeConfirmedFailed: false);

        $this->assertSame(DeliveryStatus::NeedsReview, $result->delivery_status);
        Queue::assertNotPushed(FulfillOrderJob::class);
    }

    public function test_the_reconcile_sweep_leaves_a_held_order_alone_until_its_cutoff_ends(): void
    {
        config(['services.delivery_reconciliation.stale_after_minutes' => 10]);
        $held = $this->order($this->package('ML86_PG1', 1000), ['fulfil_not_before' => now()->addMinutes(30)]);
        Order::query()->whereKey($held->id)->update(['updated_at' => now()->subHour()]);

        $this->artisan(ReconcilePendingDeliveriesCommand::class)->assertSuccessful();
        Queue::assertNotPushed(FulfillOrderJob::class);

        $this->travel(31)->minutes();
        $this->artisan(ReconcilePendingDeliveriesCommand::class)->assertSuccessful();
        Queue::assertPushed(FulfillOrderJob::class, 1);
    }
}
