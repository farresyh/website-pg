<?php

namespace Tests\Feature\Sandbox;

use App\Jobs\FulfillOrderJob;
use App\Models\Game;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\OrderDeliveryLeg;
use App\Models\Package;
use App\Models\Reseller;
use App\Models\ResellerTier;
use App\Models\ResellerWebhook;
use App\Models\ResellerWebhookDelivery;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Services\Fulfillment\OrderFulfillmentException;
use App\Services\Fulfillment\OrderFulfillmentService;
use App\Services\Fulfillment\OrderSettlementService;
use App\Services\Ledger\InsufficientBalanceException;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\PlacedVia;
use App\Services\Reseller\ResellerOrderPlacementRequest;
use App\Services\Reseller\ResellerOrderPlacementService;
use App\Services\Sandbox\SandboxOrderService;
use App\Services\Sandbox\SandboxScenario;
use App\Services\Sandbox\SandboxWallet;
use App\Services\Supplier\SupplierBalanceReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * ADR-160: every scenario ends where it says, and no real balance, ledger
 * row, supplier call or partner message comes out of any of them.
 */
class SandboxEngineTest extends TestCase
{
    use RefreshDatabase;

    private const REAL_BALANCE = 5_000;

    private Game $game;

    private Supplier $supplier;

    private Reseller $reseller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->primaryAffiliate();
        // Any call out is a failure: a test order never reaches a supplier or a partner.
        Http::preventStrayRequests();

        // Digiflazz on purpose: its status check is a re-submit, a real purchase.
        $this->supplier = Supplier::query()->updateOrCreate(['slug' => 'digiflazz'], ['name' => 'Digiflazz', 'driver' => 'digiflazz', 'api_config' => [], 'currency' => 'IDR', 'is_active' => true]);
        $this->game = Game::query()->create(['name' => 'Sandbox Game', 'slug' => 'sandbox-game']);

        $tier = ResellerTier::query()->create(['name' => 'Gold', 'markup_percent' => 5, 'is_active' => true, 'sort_order' => 1]);
        $this->reseller = Reseller::query()->create(['business_name' => 'Acme', 'reseller_tier_id' => $tier->id, 'is_active' => true]);
        $ledger = app(LedgerService::class);
        $ledger->openAccount(LedgerOwnerType::ResellerWallet, $this->reseller->id);
        $ledger->credit(LedgerOwnerType::ResellerWallet, $this->reseller->id, self::REAL_BALANCE, 'wallet_topup');
    }

    private function package(array $overrides = []): Package
    {
        return Package::query()->create(array_merge([
            'game_id' => $this->game->id, 'name' => '100 Diamonds', 'cost_price' => 1000, 'standard_selling_price' => 1200,
            'is_active' => true, 'supplier_id' => $this->supplier->id, 'supplier_package_ref' => 'REF-'.uniqid(),
        ], $overrides));
    }

    private function combo(): Package
    {
        $combo = $this->package(['name' => 'Combo', 'is_combo' => true, 'supplier_id' => null, 'supplier_package_ref' => null, 'cost_price' => 2000, 'standard_selling_price' => 2400]);
        $combo->components()->attach([$this->package()->id => ['quantity' => 1], $this->package()->id => ['quantity' => 1]]);

        return $combo->fresh();
    }

    private function place(SandboxScenario $scenario, bool $wallet = true, bool $combo = false): Order
    {
        return app(SandboxOrderService::class)->place($combo ? $this->combo() : $this->package(), $scenario, $wallet ? $this->reseller : null)->fresh();
    }

    private function advance(Order $order): Order
    {
        return app(SandboxOrderService::class)->advance($order->fresh());
    }

    private function playBalance(): int
    {
        return app(SandboxWallet::class)->balance($this->reseller);
    }

    /** The promise of the whole engine, asked after every scenario. */
    private function assertNothingRealMoved(): void
    {
        $this->assertSame(self::REAL_BALANCE, app(LedgerService::class)->balance(LedgerOwnerType::ResellerWallet, $this->reseller->id));
        $this->assertSame(0, LedgerEntry::query()->whereNotIn('owner_type', ['reseller_test_wallet'])->where('type', '!=', 'wallet_topup')->count(), 'a real ledger row was written');
        $this->assertSame(0, SupplierLedgerEntry::query()->count(), 'a supplier drawdown was written');
        $this->assertSame(0, ResellerWebhookDelivery::query()->count(), 'the reseller was told');
        Http::assertNothingSent();
    }

    /** @return array<string, array{SandboxScenario, bool, DeliveryStatus, DeliveryStatus}> scenario, combo, at once, in the end */
    public static function scenarios(): array
    {
        return [
            'delivered' => [SandboxScenario::Delivered, false, DeliveryStatus::Delivered, DeliveryStatus::Delivered],
            'failed' => [SandboxScenario::Failed, false, DeliveryStatus::Failed, DeliveryStatus::Failed],
            'pending then delivered' => [SandboxScenario::PendingDelivered, false, DeliveryStatus::Pending, DeliveryStatus::Delivered],
            'pending then failed' => [SandboxScenario::PendingFailed, false, DeliveryStatus::Pending, DeliveryStatus::Failed],
            'needs review' => [SandboxScenario::NeedsReview, false, DeliveryStatus::NeedsReview, DeliveryStatus::NeedsReview],
            'failed then refunded' => [SandboxScenario::FailedRefunded, false, DeliveryStatus::Failed, DeliveryStatus::Failed],
            'combo delivered' => [SandboxScenario::Delivered, true, DeliveryStatus::Delivered, DeliveryStatus::Delivered],
            'combo failed' => [SandboxScenario::Failed, true, DeliveryStatus::Failed, DeliveryStatus::Failed],
            'combo pending then delivered' => [SandboxScenario::PendingDelivered, true, DeliveryStatus::Pending, DeliveryStatus::Delivered],
            'combo pending then failed' => [SandboxScenario::PendingFailed, true, DeliveryStatus::Pending, DeliveryStatus::Failed],
            'combo needs review' => [SandboxScenario::NeedsReview, true, DeliveryStatus::NeedsReview, DeliveryStatus::NeedsReview],
            'combo partly delivered' => [SandboxScenario::ComboPartial, true, DeliveryStatus::PartiallyDelivered, DeliveryStatus::PartiallyDelivered],
        ];
    }

    #[DataProvider('scenarios')]
    public function test_a_wallet_order_plays_its_scenario_and_moves_nothing_real(SandboxScenario $scenario, bool $combo, DeliveryStatus $first, DeliveryStatus $last): void
    {
        ResellerWebhook::query()->forceCreate(['reseller_id' => $this->reseller->id, 'url' => 'https://partner.example/hook', 'secret' => 'x', 'is_active' => true]);

        $order = $this->place($scenario, combo: $combo);
        $price = $combo ? 2100 : 1050; // cost at the 5% tier

        $this->assertSame($first, $order->delivery_status);
        $this->assertTrue($order->is_test);
        $this->assertSame(PlacedVia::Sandbox, $order->placed_via);
        $this->assertSame($price, $order->final_amount);
        $this->assertSame(SandboxWallet::OPENING_BALANCE_SEN - $price, $this->playBalance());

        $this->assertSame($last, $this->advance($order)->delivery_status);
        $this->assertNothingRealMoved();
    }

    #[DataProvider('scenarios')]
    public function test_a_storefront_order_plays_its_scenario_and_moves_nothing_real(SandboxScenario $scenario, bool $combo, DeliveryStatus $first, DeliveryStatus $last): void
    {
        if ($scenario === SandboxScenario::FailedRefunded) {
            $this->expectException(ValidationException::class);
        }

        $order = $this->place($scenario, wallet: false, combo: $combo);

        $this->assertSame($first, $order->delivery_status);
        $this->assertSame($combo ? 2400 : 1200, $order->final_amount);
        $this->assertSame($last, $this->advance($order)->delivery_status);
        $this->assertNothingRealMoved();
    }

    public function test_the_automatic_refund_goes_to_the_test_balance_once(): void
    {
        $order = $this->place(SandboxScenario::FailedRefunded);

        $this->advance($order);
        $this->advance($order);

        $this->assertSame(SandboxWallet::OPENING_BALANCE_SEN, $this->playBalance());
        $this->assertTrue($order->fresh()->isAlreadyRefundedToWallet());
        $this->assertTrue(Order::query()->compensated()->whereKey($order->id)->exists());
        $this->assertNothingRealMoved();
    }

    public function test_a_partly_delivered_combo_refunds_the_missing_half_to_the_play_balance(): void
    {
        $order = $this->place(SandboxScenario::ComboPartial, combo: true);

        app(OrderSettlementService::class)->settle($order, null);

        $this->assertSame(SandboxWallet::OPENING_BALANCE_SEN - 1050, $this->playBalance());
        $this->assertNothingRealMoved();
    }

    public function test_a_test_order_with_no_test_balance_is_never_compensated(): void
    {
        $order = $this->place(SandboxScenario::Failed, wallet: false);

        $this->expectException(OrderFulfillmentException::class);
        app(OrderSettlementService::class)->settle($order, 1);
    }

    public function test_a_cutoff_holds_the_order_and_then_delivers_it(): void
    {
        Queue::fake();
        $order = $this->place(SandboxScenario::Cutoff);
        (new FulfillOrderJob($order))->handle(app(OrderFulfillmentService::class));

        $order = $order->fresh();
        $this->assertSame(DeliveryStatus::NotStarted, $order->delivery_status);
        $this->assertTrue($order->fulfil_not_before->isFuture());

        $this->assertSame(DeliveryStatus::Delivered, $this->advance($order)->delivery_status);
        $this->assertSame(['hold' => 'success', 'initial' => 'failed'], $order->resendAttempts()->pluck('outcome', 'attempt_type')->sortKeys()->all());
        $this->assertNothingRealMoved();
    }

    public function test_the_sweep_moves_waiting_test_orders_only_after_a_moment(): void
    {
        $pending = $this->place(SandboxScenario::PendingDelivered);
        $refund = $this->place(SandboxScenario::FailedRefunded);
        $failed = $this->place(SandboxScenario::Failed);
        $late = $this->place(SandboxScenario::PendingFailedRefunded);

        $this->artisan('app:advance-sandbox-orders')->assertSuccessful();
        $this->assertSame(DeliveryStatus::Pending, $pending->fresh()->delivery_status);

        $this->travel(1)->minutes();
        $this->artisan('app:advance-sandbox-orders')->assertSuccessful();

        $this->assertSame(DeliveryStatus::Delivered, $pending->fresh()->delivery_status);
        $this->assertTrue($refund->fresh()->isAlreadyRefundedToWallet());
        $this->assertFalse($failed->fresh()->isAlreadyRefundedToWallet());
        $this->assertSame(DeliveryStatus::Failed, $late->fresh()->delivery_status);
        $this->travel(1)->minutes();
        $this->artisan('app:advance-sandbox-orders')->assertSuccessful();
        $this->assertTrue($late->fresh()->isAlreadyRefundedToWallet());
        $this->assertNothingRealMoved();
    }

    public function test_the_real_sweeps_leave_a_waiting_test_order_alone(): void
    {
        $pending = $this->place(SandboxScenario::PendingFailed);
        $failed = $this->place(SandboxScenario::FailedRefunded);

        $this->travel(3)->hours();
        $this->artisan('app:refund-failed-wallet-orders')->assertSuccessful();
        $this->artisan('app:reconcile-pending-deliveries')->assertSuccessful();

        $this->assertSame(DeliveryStatus::Pending, $pending->fresh()->delivery_status);
        $this->assertFalse($failed->fresh()->isAlreadyRefundedToWallet());
        $this->assertNothingRealMoved();
    }

    public function test_an_empty_test_balance_refuses_the_order(): void
    {
        app(SandboxWallet::class)->setBalance($this->reseller, 0, null);

        try {
            $this->place(SandboxScenario::Delivered);
            $this->fail('Expected InsufficientBalanceException.');
        } catch (InsufficientBalanceException) {
            $this->assertSame(0, Order::query()->count());
        }
        $this->assertNothingRealMoved();
    }

    public function test_the_test_balance_opens_once_and_can_be_set(): void
    {
        $wallet = app(SandboxWallet::class);
        $wallet->open($this->reseller);
        $wallet->open($this->reseller);
        $this->assertSame(SandboxWallet::OPENING_BALANCE_SEN, $wallet->balance($this->reseller));

        $wallet->setBalance($this->reseller, 250, null);
        $this->assertSame(250, $wallet->balance($this->reseller));
        $this->assertNothingRealMoved();
    }

    public function test_a_test_order_never_answers_for_a_real_one_with_the_same_key(): void
    {
        Queue::fake();
        $test = $this->place(SandboxScenario::Delivered);

        $this->assertNull(app(ResellerOrderPlacementService::class)->findByIdempotencyKey($this->reseller, $test->checkout_idempotency_key));
    }

    public function test_a_waiting_test_order_blocks_nothing_real(): void
    {
        $this->place(SandboxScenario::PendingDelivered);
        $this->place(SandboxScenario::PendingDelivered, combo: true);
        $this->assertSame(2, OrderDeliveryLeg::query()->where('status', 'pending')->count());

        $this->assertSame(0, OrderDeliveryLeg::query()->ofRealOrder()->count());
        $blockers = (new \ReflectionMethod(SupplierBalanceReader::class, 'state'))->invoke(app(SupplierBalanceReader::class), $this->supplier);
        $this->assertSame([], $blockers['in_flight']);
    }

    public function test_test_orders_run_on_their_own_lane_behind_everything_real(): void
    {
        Queue::fake();
        $this->place(SandboxScenario::Delivered);
        $this->place(SandboxScenario::Delivered, combo: true);

        Queue::assertPushedOn('sandbox', FulfillOrderJob::class);
        Queue::assertNotPushed(FulfillOrderJob::class, fn ($job) => $job->queue !== 'sandbox');
        $lanes = config('horizon.defaults.supervisor-default.queue');
        $this->assertSame('sandbox', end($lanes));
    }

    public function test_a_scenario_that_does_not_fit_the_order_is_refused(): void
    {
        foreach ([[SandboxScenario::ComboPartial, false], [SandboxScenario::Cutoff, true]] as [$scenario, $combo]) {
            try {
                $this->place($scenario, combo: $combo);
                $this->fail("{$scenario->value} should be refused.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('scenario', $e->errors());
            }
        }
        $this->assertSame(0, Order::query()->count());
    }

    public function test_old_test_orders_are_deleted_and_real_ones_are_kept(): void
    {
        $test = $this->place(SandboxScenario::Delivered, combo: true);
        Queue::fake();
        $real = app(ResellerOrderPlacementService::class)->placeOrder($this->reseller, new ResellerOrderPlacementRequest(
            playerId: '1', serverId: null, costPriceSen: 100, standardSellingPriceSen: 100, idempotencyKey: 'real', placedVia: PlacedVia::ResellerApi,
        ))->order;
        $this->travel(31)->days();
        $recent = $this->place(SandboxScenario::Delivered);

        $this->artisan('app:prune-sandbox-orders')->assertSuccessful();

        $this->assertEqualsCanonicalizing([$real->id, $recent->id], Order::query()->pluck('id')->all());
        $this->assertDatabaseMissing('sandbox_orders', ['order_id' => $test->id]);
        $this->assertDatabaseMissing('order_delivery_legs', ['order_id' => $test->id]);
    }
}
