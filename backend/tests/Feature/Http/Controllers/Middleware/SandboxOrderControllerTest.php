<?php

namespace Tests\Feature\Http\Controllers\Middleware;

use App\Models\AdminUser;
use App\Models\Game;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\OrderResendAttempt;
use App\Models\Package;
use App\Models\Reseller;
use App\Models\ResellerTier;
use App\Models\SandboxOrder;
use App\Models\Supplier;
use App\Models\Voucher;
use App\Services\Sandbox\SandboxWallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The admin sandbox screen's endpoints. What each scenario does, and that
 * nothing real moves, is SandboxEngineTest's to prove; here it is that the
 * screen reaches the engine, and never a real order.
 */
class SandboxOrderControllerTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/middleware/sandbox';

    private Game $game;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->primaryAffiliate();
        Http::preventStrayRequests();
        // Digiflazz on purpose: its status check is a re-submit, a real purchase.
        $this->supplier = Supplier::query()->updateOrCreate(['slug' => 'digiflazz'], ['name' => 'Digiflazz', 'driver' => 'digiflazz', 'api_config' => [], 'currency' => 'IDR', 'is_active' => true]);
        $this->game = Game::query()->create(['name' => 'Sandbox Game', 'slug' => 'sandbox-game']);
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin', 'name' => 'Test Admin']));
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

        return $combo;
    }

    private function reseller(array $overrides = []): Reseller
    {
        $tier = ResellerTier::query()->firstOrCreate(['name' => 'Gold'], ['markup_percent' => 5, 'is_active' => true, 'sort_order' => 1]);

        return Reseller::query()->forceCreate(['business_name' => 'Acme', 'reseller_tier_id' => $tier->id, 'is_active' => true, ...$overrides]);
    }

    private function place(string $scenario, ?Package $package = null, ?Reseller $reseller = null): TestResponse
    {
        return $this->postJson(self::URL, array_filter([
            'package_id' => ($package ?? $this->package())->id, 'scenario' => $scenario, 'reseller_id' => $reseller?->id,
        ]));
    }

    private function realOrder(string $status = 'failed'): Order
    {
        $package = $this->package();

        return Order::query()->create([
            'placed_via' => 'storefront', 'affiliate_id' => $this->primaryAffiliate()->id, 'order_number' => 'PG-REAL-1', 'is_test' => false,
            'customer_email' => 'buyer@example.com', 'player_id' => '123456', 'game_id' => $this->game->id, 'package_id' => $package->id,
            'supplier_id' => $this->supplier->id, 'supplier_product_ref' => $package->supplier_package_ref,
            'cost_price' => 1000, 'standard_selling_price' => 1200, 'selling_price' => 1200, 'transaction_fee' => 0, 'final_amount' => 1200,
            'platform_profit' => 200, 'affiliate_profit' => 0, 'payment_status' => 'paid', 'delivery_status' => $status,
        ]);
    }

    public function test_a_storefront_test_order_is_placed_and_played(): void
    {
        $response = $this->place('delivered')->assertCreated();

        $response->assertJsonPath('is_test', true)
            ->assertJsonPath('delivery_status', 'delivered')
            ->assertJsonPath('wallet_reseller', null)
            ->assertJsonPath('sandbox', ['scenario' => 'delivered', 'next_step' => null]);
        $this->assertSame(0, LedgerEntry::query()->count());
        Http::assertNothingSent();
    }

    public function test_a_reseller_test_order_is_paid_from_its_test_balance(): void
    {
        $reseller = $this->reseller();

        $this->place('delivered', reseller: $reseller)->assertCreated()
            ->assertJsonPath('wallet_reseller.business_name', 'Acme')
            ->assertJsonPath('final_amount', 1050);

        $this->assertSame(SandboxWallet::OPENING_BALANCE_SEN - 1050, app(SandboxWallet::class)->balance($reseller));
        $this->assertSame(0, LedgerEntry::query()->where('owner_type', 'reseller_wallet')->count());
    }

    public function test_a_waiting_order_says_what_comes_next_and_can_be_moved_on(): void
    {
        $id = $this->place('pending_failed')->assertJsonPath('sandbox.next_step', 'answer')->json('id');
        $this->postJson(self::URL."/{$id}/advance")->assertOk()->assertJsonPath('delivery_status', 'failed')->assertJsonPath('sandbox.next_step', null);

        $id = $this->place('cutoff')->assertJsonPath('sandbox.next_step', 'send')->json('id');
        $this->postJson(self::URL."/{$id}/advance")->assertOk()->assertJsonPath('delivery_status', 'delivered');

        $id = $this->place('failed_refunded', reseller: $this->reseller())->assertJsonPath('sandbox.next_step', 'refund')->json('id');
        $this->postJson(self::URL."/{$id}/advance")->assertOk()->assertJsonPath('wallet_refunded', true)->assertJsonPath('sandbox.next_step', null);
    }

    public function test_an_order_no_worker_has_taken_yet_can_be_sent_from_the_screen(): void
    {
        Queue::fake();
        $id = $this->place('delivered')->assertJsonPath('delivery_status', 'not_started')->assertJsonPath('sandbox.next_step', 'send')->json('id');

        $this->postJson(self::URL."/{$id}/advance")->assertOk()->assertJsonPath('delivery_status', 'delivered');
    }

    /** @return array<string, array{string, string, array<string, mixed>, string}> */
    public static function refusedOrders(): array
    {
        return [
            'switched off' => ['delivered', 'reseller_id', ['is_active' => false], 'This reseller is switched off.'],
            'no tier' => ['delivered', 'reseller_id', ['reseller_tier_id' => null], 'This reseller has no tier, so it has no price.'],
            'combo scenario on a single package' => ['combo_partial', 'scenario', [], 'Partly delivered needs a combo package.'],
        ];
    }

    #[DataProvider('refusedOrders')]
    public function test_an_order_that_cannot_be_placed_says_why(string $scenario, string $field, array $reseller, string $message): void
    {
        $this->place($scenario, reseller: $this->reseller($reseller))->assertUnprocessable()->assertJsonPath("errors.{$field}.0", $message);

        $this->assertSame(0, Order::query()->count());
    }

    public function test_an_empty_test_balance_refuses_the_order_in_plain_words(): void
    {
        $reseller = $this->reseller();
        $this->putJson(self::URL."/balances/{$reseller->id}", ['balance_sen' => 0])->assertOk()->assertJsonPath('test_balance_sen', 0);

        $this->place('delivered', reseller: $reseller)->assertUnprocessable()->assertJsonValidationErrors('reseller_id');
        $this->assertSame(0, Order::query()->count());
    }

    public function test_the_balances_list_every_reseller_and_an_unopened_one_shows_what_it_opens_with(): void
    {
        $first = $this->reseller();
        $second = $this->reseller(['business_name' => 'Beta']);
        app(SandboxWallet::class)->setBalance($second, 0, null);

        $this->getJson(self::URL.'/balances')->assertOk()
            ->assertJsonPath('data.0.test_balance_sen', SandboxWallet::OPENING_BALANCE_SEN)
            ->assertJsonPath('data.0.tier_name', 'Gold')
            ->assertJsonPath('data.1.test_balance_sen', 0);
        $this->assertDatabaseMissing('ledger_accounts', ['owner_type' => 'reseller_test_wallet', 'owner_id' => $first->id]);

        $this->putJson(self::URL."/balances/{$first->id}", ['balance_sen' => SandboxWallet::MAX_BALANCE_SEN + 1])->assertUnprocessable();
    }

    public function test_a_failed_order_can_be_sent_again_with_another_scenario(): void
    {
        $id = $this->place('failed')->assertJsonPath('delivery_status', 'failed')->json('id');
        $bigger = $this->package(['name' => '200 Diamonds']);

        $this->postJson(self::URL."/{$id}/replay", ['scenario' => 'needs_review'])->assertOk()
            ->assertJsonPath('delivery_status', 'needs_review')->assertJsonPath('sandbox.scenario', 'needs_review');
        $this->postJson(self::URL."/{$id}/confirm-failed", ['note' => 'Asked, never delivered'])->assertOk()->assertJsonPath('delivery_status', 'failed');
        $this->postJson(self::URL."/{$id}/replay", ['scenario' => 'delivered', 'package_id' => $bigger->id])->assertOk()
            ->assertJsonPath('delivery_status', 'delivered')->assertJsonPath('package.name', '200 Diamonds');
        $this->assertSame(2, OrderResendAttempt::query()->where('attempt_type', 'resend')->where('triggered_by', 'Test Admin')->count());

        Http::assertNothingSent();
    }

    public function test_a_combo_sends_only_what_was_not_delivered(): void
    {
        $id = $this->place('combo_partial', $this->combo())->assertJsonPath('delivery_status', 'partially_delivered')->json('id');
        $delivered = Order::query()->findOrFail($id)->deliveryLegs()->where('status', 'delivered')->sole();

        $this->postJson(self::URL."/{$id}/replay", ['scenario' => 'delivered'])->assertOk()->assertJsonPath('delivery_status', 'delivered');

        $this->assertSame($delivered->supplier_reference, $delivered->fresh()->supplier_reference);
    }

    public function test_a_refused_replay_leaves_the_scenario_as_it_was(): void
    {
        $delivered = $this->place('delivered')->json('id');
        $failed = $this->place('failed')->json('id');
        $combo = $this->place('failed', $this->combo())->json('id');
        $refunded = $this->place('failed', $this->combo(), $this->reseller())->json('id');
        $this->postJson(self::URL."/{$refunded}/refund")->assertOk();

        $this->postJson(self::URL."/{$delivered}/replay", ['scenario' => 'failed'])->assertUnprocessable()->assertJsonValidationErrors('delivery_status');
        $this->postJson(self::URL."/{$failed}/replay", ['scenario' => 'cutoff'])->assertUnprocessable()->assertJsonValidationErrors('scenario');
        $this->postJson(self::URL."/{$failed}/replay", ['scenario' => 'failed_refunded'])->assertUnprocessable()->assertJsonValidationErrors('scenario');
        $this->postJson(self::URL."/{$combo}/replay", ['scenario' => 'delivered', 'package_id' => $this->package()->id])->assertUnprocessable()->assertJsonValidationErrors('package_id');
        $this->postJson(self::URL."/{$refunded}/replay", ['scenario' => 'delivered'])->assertUnprocessable()->assertJsonValidationErrors('delivery_status');

        $this->assertSame(['delivered', 'failed', 'failed', 'failed'], SandboxOrder::query()->orderBy('order_id')->get()->map(fn ($s) => $s->scenario->value)->all());
    }

    /** A test order of the old screen has no scenario until it is sent again. */
    public function test_a_test_order_with_no_scenario_opens_and_can_be_sent_again(): void
    {
        $id = $this->place('failed')->json('id');
        SandboxOrder::query()->delete();

        $this->getJson(self::URL."/{$id}")->assertOk()->assertJsonPath('sandbox', ['scenario' => null, 'next_step' => null]);
        $this->postJson(self::URL."/{$id}/replay", ['scenario' => 'delivered'])->assertOk()->assertJsonPath('delivery_status', 'delivered');
    }

    public function test_a_replay_at_a_loss_needs_a_reason(): void
    {
        $id = $this->place('failed')->json('id');
        $dear = $this->package(['cost_price' => 5000, 'standard_selling_price' => 6000]);

        $this->postJson(self::URL."/{$id}/replay", ['scenario' => 'delivered', 'package_id' => $dear->id])->assertUnprocessable();
        $this->postJson(self::URL."/{$id}/replay", ['scenario' => 'delivered', 'package_id' => $dear->id, 'override_reason' => 'Testing a loss'])->assertOk();
    }

    public function test_a_refund_goes_to_the_test_balance_once_and_never_as_a_voucher(): void
    {
        $reseller = $this->reseller();
        $wallet = $this->place('failed', reseller: $reseller)->json('id');
        $storefront = $this->place('failed')->json('id');

        $this->postJson(self::URL."/{$wallet}/refund")->assertOk()->assertJsonPath('wallet_refunded', true);
        $this->postJson(self::URL."/{$wallet}/refund")->assertUnprocessable();
        $this->postJson(self::URL."/{$storefront}/refund")->assertUnprocessable();

        $this->assertSame(SandboxWallet::OPENING_BALANCE_SEN, app(SandboxWallet::class)->balance($reseller));
        $this->assertSame(0, Voucher::query()->count());
    }

    public function test_a_needs_review_order_can_be_marked_delivered_but_not_a_combo(): void
    {
        $body = ['supplier_ref' => 'TEST-1', 'supplier_price' => 4.75];
        $id = $this->place('needs_review')->json('id');
        $combo = $this->place('needs_review', $this->combo())->json('id');

        $this->postJson(self::URL."/{$id}/mark-delivered", $body)->assertOk()->assertJsonPath('delivery_status', 'delivered')->assertJsonPath('supplier_ref', 'TEST-1');
        $this->postJson(self::URL."/{$id}/mark-delivered", $body)->assertUnprocessable();
        $this->postJson(self::URL."/{$combo}/mark-delivered", $body)->assertUnprocessable();
        $this->assertSame(0, LedgerEntry::query()->count());
    }

    public function test_the_list_shows_test_orders_only_with_what_they_play(): void
    {
        $this->realOrder();
        $number = $this->place('needs_review', reseller: $this->reseller())->json('order_number');

        $this->getJson(self::URL)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.order_number', $number)
            ->assertJsonPath('data.0.sandbox.scenario', 'needs_review')
            ->assertJsonPath('data.0.wallet_reseller.business_name', 'Acme');
        $this->getJson(self::URL.'?search=nothing')->assertOk()->assertJsonCount(0, 'data');
    }

    /** @return array<string, array{string, string, array<string, mixed>}> */
    public static function actions(): array
    {
        return [
            'open' => ['GET', '', []],
            'packages' => ['GET', '/resend-options', []],
            'move on' => ['POST', '/advance', []],
            'send again' => ['POST', '/replay', ['scenario' => 'delivered']],
            'refund' => ['POST', '/refund', []],
            'mark delivered' => ['POST', '/mark-delivered', ['supplier_ref' => 'X', 'supplier_price' => 1]],
            'confirm failed' => ['POST', '/confirm-failed', ['note' => 'x']],
            'delete' => ['DELETE', '', []],
        ];
    }

    #[DataProvider('actions')]
    public function test_no_action_reaches_a_real_order(string $method, string $path, array $body): void
    {
        $order = $this->realOrder('needs_review');
        $before = $order->fresh()->getAttributes();

        $this->json($method, self::URL."/{$order->id}{$path}", $body)->assertNotFound();

        $this->assertSame($before, $order->fresh()->getAttributes());
    }

    #[DataProvider('actions')]
    public function test_only_a_super_admin_may_use_it(string $method, string $path, array $body): void
    {
        $id = $this->place('needs_review')->json('id');
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'admin']));

        $this->json($method, self::URL."/{$id}{$path}", $body)->assertForbidden();
        $this->getJson(self::URL.'/balances')->assertForbidden();
    }

    public function test_deleting_takes_the_attempts_and_the_scenario_and_leaves_real_orders(): void
    {
        $real = $this->realOrder();
        $first = $this->place('failed')->json('id');
        $this->place('delivered');
        $this->assertSame(2, OrderResendAttempt::query()->count());

        $this->deleteJson(self::URL."/{$first}")->assertOk();
        $this->assertSame([1, 1], [OrderResendAttempt::query()->count(), SandboxOrder::query()->count()]);

        $this->deleteJson(self::URL)->assertOk();
        $this->assertSame([0, 0], [OrderResendAttempt::query()->count(), SandboxOrder::query()->count()]);
        $this->assertSame([$real->id], Order::query()->pluck('id')->all());
    }
}
