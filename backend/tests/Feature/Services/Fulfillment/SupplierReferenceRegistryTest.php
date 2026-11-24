<?php

namespace Tests\Feature\Services\Fulfillment;

use App\Models\Game;
use App\Models\LateSupplierResult;
use App\Models\Order;
use App\Models\OrderDeliveryLeg;
use App\Models\OrderResendAttempt;
use App\Models\Package;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\SupplierReference;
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
 * ADR-102 2026-11-24 addendum: every reference sent is registered before the
 * supplier call (decisions 2-3), and an automatic failover or hold follow-up
 * is never sent once the supplier reported a late Success (decision 9, F1).
 */
class SupplierReferenceRegistryTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{ref: string, product: string, registered: bool}> */
    private array $sent = [];

    private Supplier $digiflazz;

    private Game $game;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->travelTo('2026-11-22 16:30:00');

        $this->digiflazz = Supplier::query()->create(['name' => 'Digiflazz', 'slug' => 'digiflazz', 'api_config' => [], 'currency' => 'IDR', 'is_active' => true]);
        $this->game = Game::query()->create(['name' => 'Mobile Legends', 'slug' => 'mobile-legends']);
    }

    /** @param  list<SupplierResponse>  $responses  answered in order */
    private function service(array $responses): OrderFulfillmentService
    {
        $test = $this;
        $supplierId = $this->digiflazz->id;
        $adapter = new class($responses, $test, $supplierId) implements SupplierAdapter
        {
            public function __construct(private array $responses, private readonly SupplierReferenceRegistryTest $test, private readonly int $supplierId) {}

            public function createOrder(SupplierOrderRequest $request): SupplierResponse
            {
                // Read on its own connection state: the row must already be there when the supplier is called.
                $registered = SupplierReference::query()->where('supplier_id', $this->supplierId)
                    ->where('reference', $request->referenceNumber)
                    ->where('supplier_product_ref', $request->productRef)
                    ->exists();
                $this->test->recordSent($request->referenceNumber, $request->productRef, $registered);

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

    public function recordSent(string $ref, string $product, bool $registered): void
    {
        $this->sent[] = ['ref' => $ref, 'product' => $product, 'registered' => $registered];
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

    private function order(Package $package, array $overrides = []): Order
    {
        return Order::query()->create(array_merge([
            'placed_via' => 'storefront',
            'affiliate_id' => $this->primaryAffiliate()->id,
            'order_number' => 'KRS-REG-'.uniqid(),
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

    private function lateSuccess(Order $order, string $reference): void
    {
        LateSupplierResult::query()->create([
            'order_id' => $order->id,
            'outcome' => SupplierOutcome::Success->value,
            'supplier_reference' => $reference,
            'payload' => ['status' => 'Sukses'],
        ]);
    }

    public function test_every_send_is_registered_before_the_supplier_call_and_a_failover_keeps_both_references(): void
    {
        $first = $this->package('ML86_PG1', 1000);
        $this->package('ML86_PG2', 1050);
        $order = $this->order($first);

        $service = $this->service([self::gagal('66'), SupplierResponse::success(['supplier_ref' => 'SN-1', 'price' => 1])]);
        $service->fulfill($service->fulfill($order));

        $this->assertSame([true, true], array_column($this->sent, 'registered'));
        $this->assertNotSame($this->sent[0]['ref'], $this->sent[1]['ref']);
        $this->assertSame(
            [[$this->sent[0]['ref'], 'ML86_PG1'], [$this->sent[1]['ref'], 'ML86_PG2']],
            SupplierReference::query()->where('order_id', $order->id)->orderBy('id')->get()
                ->map(fn (SupplierReference $r) => [$r->reference, $r->supplier_product_ref])->all(),
        );
    }

    public function test_a_resubmit_of_the_same_reference_is_registered_once(): void
    {
        $order = $this->order($this->package('ML86_PG1', 1000), [
            'delivery_status' => DeliveryStatus::NeedsReview->value,
            'reference_number' => 'PG-RESUBMIT-1',
        ]);
        SupplierReference::register($this->digiflazz->id, 'PG-RESUBMIT-1', $order->id, null, 'ML86_PG1');

        $this->service([SupplierResponse::success(['supplier_ref' => 'SN-1', 'price' => 1])])->fulfill($order);

        $this->assertSame('PG-RESUBMIT-1', $this->sent[0]['ref']);
        $this->assertSame(1, SupplierReference::query()->where('order_id', $order->id)->count());
    }

    public function test_a_combo_leg_send_is_registered_with_its_component_sku(): void
    {
        $component = $this->package('ML86_LEG', 500);
        $combo = Package::query()->create([
            'game_id' => $this->game->id, 'name' => 'Combo', 'is_combo' => true,
            'denomination' => 172, 'cost_price' => 500, 'standard_selling_price' => 600, 'markup_percent' => 20,
        ]);
        $combo->components()->attach($component->id, ['quantity' => 1, 'sort_order' => 0]);
        $order = $this->order($combo, ['supplier_id' => null, 'supplier_product_ref' => null, 'cost_price' => 500, 'standard_selling_price' => 600]);

        $this->service([SupplierResponse::success(['supplier_ref' => 'SN-1', 'price' => 1])])->fulfill($order);

        $leg = OrderDeliveryLeg::query()->where('order_id', $order->id)->sole();
        $this->assertTrue($this->sent[0]['registered']);
        $row = SupplierReference::query()->where('order_id', $order->id)->sole();
        $this->assertSame([$leg->reference_number, $leg->id, 'ML86_LEG'], [$row->reference, $row->order_delivery_leg_id, $row->supplier_product_ref]);
    }

    /** Decision 9 (F1): the follow-up closes as Failed instead of being sent, so the reconcile sweep can't loop it. */
    public function test_a_failover_follow_up_is_not_sent_after_a_late_success_and_the_order_fails(): void
    {
        $first = $this->package('ML86_PG1', 1000);
        $this->package('ML86_PG2', 1050);
        $order = $this->order($first);

        $service = $this->service([self::gagal('66')]);
        $requeued = $service->fulfill($order);
        $this->lateSuccess($order, $this->sent[0]['ref']);

        $result = $service->fulfill($requeued);

        $this->assertCount(1, $this->sent);
        $this->assertSame(DeliveryStatus::Failed, $result->delivery_status);
        $this->assertSame('failed', OrderResendAttempt::query()->where('order_id', $order->id)->where('attempt_type', 'failover')->sole()->outcome);
        // The late Success still keeps the wallet auto-refund and the cash refund away (Q1).
        $this->assertTrue(Order::query()->withLateSupplierResult()->whereKey($order->id)->exists());
    }

    public function test_a_held_order_is_not_sent_after_a_late_success(): void
    {
        $package = $this->package('ML86_PG1', 1000);
        // Cutoff 23:00–00:30 WIB; now is 23:30 WIB.
        SupplierProduct::query()->create([
            'supplier_id' => $this->digiflazz->id, 'external_ref' => 'ML86_PG1', 'name' => 'ML86_PG1', 'price_sen' => 1000,
            'status_raw' => 'active', 'cutoff_start_min' => 23 * 60, 'cutoff_end_min' => 30, 'last_synced_at' => now(),
        ]);
        $order = $this->order($package);

        $service = $this->service([self::gagal('58')]);
        $held = $service->fulfill($order);
        $this->assertNotNull($held->fulfil_not_before);
        $this->lateSuccess($order, $this->sent[0]['ref']);
        $this->travelTo($held->fulfil_not_before->addMinute());

        $result = $service->fulfill($held->fresh());

        $this->assertCount(1, $this->sent);
        $this->assertSame(DeliveryStatus::Failed, $result->delivery_status);
        $this->assertSame('failed', OrderResendAttempt::query()->where('order_id', $order->id)->where('attempt_type', 'hold')->sole()->outcome);
    }

    public function test_a_failover_follow_up_without_a_late_success_is_sent_as_before(): void
    {
        $first = $this->package('ML86_PG1', 1000);
        $this->package('ML86_PG2', 1050);
        $order = $this->order($first);
        $this->lateSuccess($this->order($first, ['order_number' => 'KRS-OTHER']), 'PG-SOMEONE-ELSE');

        $service = $this->service([self::gagal('66'), SupplierResponse::success(['supplier_ref' => 'SN-1', 'price' => 1])]);
        $result = $service->fulfill($service->fulfill($order));

        $this->assertCount(2, $this->sent);
        $this->assertSame(DeliveryStatus::Delivered, $result->delivery_status);
    }
}
