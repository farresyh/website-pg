<?php

namespace Tests\Feature\Http\Controllers\Webhooks;

use App\Models\AdminUser;
use App\Models\Game;
use App\Models\LateSupplierResult;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\OrderDeliveryLeg;
use App\Models\Package;
use App\Models\Supplier;
use App\Models\SupplierReference;
use App\Models\SupplierTransfer;
use App\Services\Fulfillment\OrderFulfillmentService;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\PaymentStatus;
use App\Services\Supplier\SupplierOutcome;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * ADR-069 decision 9 — the inbound Digiflazz webhook: the two auth
 * gates (signature + config-driven IP allowlist), the order-match
 * guards (unknown ref, wrong supplier, sku mismatch), outcome routing
 * (Sukses -> Delivered, Gagal -> Failed), the balance fold-in, and
 * the already-finalized no-op that a duplicate delivery / webhook-vs-
 * poll race lands on.
 */
class DigiflazzWebhookControllerTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'wh-secret-abc';

    private const DIGIFLAZZ_IP = '52.74.250.133';

    private function digiflazzSupplier(array $config = []): Supplier
    {
        return Supplier::query()->firstOrCreate(
            ['slug' => 'digiflazz'],
            [
                'name' => 'Digiflazz',
                'currency' => 'IDR',
                'balance' => 5000,
                'api_config' => array_merge(['webhook_secret' => self::SECRET], $config),
            ],
        );
    }

    private function pendingOrder(array $overrides = []): Order
    {
        $supplierId = $overrides['supplier_id'] ?? $this->digiflazzSupplier()->id;

        return Order::query()->create(array_merge(['placed_via' => 'storefront',
            'affiliate_id' => $this->primaryAffiliate()->id,
            'order_number' => 'KRS-DGF-1',
            'reference_number' => 'REF-DGF-1',
            'customer_email' => 'buyer@example.com',
            'player_id' => '900000001',
            'server_id' => '1234',
            'supplier_id' => $supplierId,
            'supplier_product_ref' => 'mlbb5',
            'cost_price' => 900,
            'standard_selling_price' => 900,
            'selling_price' => 1000,
            'transaction_fee' => 100,
            'final_amount' => 1100,
            'platform_profit' => 150,
            'affiliate_profit' => 0,
            'payment_status' => PaymentStatus::Paid->value,
            'delivery_status' => DeliveryStatus::Pending->value,
            'payment_gateway' => 'chip',
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $data  the `data` object of the payload
     */
    private function sendWebhook(array $data, array $opts = []): TestResponse
    {
        $secret = $opts['secret'] ?? self::SECRET;
        $ip = $opts['ip'] ?? self::DIGIFLAZZ_IP;
        $event = $opts['event'] ?? 'update';
        $userAgent = $opts['user_agent'] ?? 'Digiflazz-Hookshot';

        $body = json_encode(['data' => $data], JSON_UNESCAPED_SLASHES);

        $server = [
            'REMOTE_ADDR' => $ip,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_USER_AGENT' => $userAgent,
        ];

        if ($event !== null) {
            $server['HTTP_X_DIGIFLAZZ_EVENT'] = $event;
        }

        if (! array_key_exists('no_signature', $opts)) {
            $server['HTTP_X_HUB_SIGNATURE'] = 'sha1='.hash_hmac('sha1', $body, $secret);
        }

        return $this->call('POST', '/api/webhooks/digiflazz', [], [], [], $server, $body);
    }

    private function suksesData(Order $order, array $overrides = []): array
    {
        return array_merge([
            'ref_id' => $order->reference_number,
            'customer_no' => '900000001.1234',
            'buyer_sku_code' => $order->supplier_product_ref,
            'status' => 'Sukses',
            'rc' => '00',
            'sn' => 'SN-999888',
            'price' => 4500,
            'buyer_last_saldo' => 3200,
            'message' => 'Transaksi Sukses',
        ], $overrides);
    }

    public function test_a_signed_sukses_callback_finalizes_the_pending_order_as_delivered(): void
    {
        $order = $this->pendingOrder();
        // ADR-134: the real cost is at what the deposit cost, 0.0239 sen a rupiah.
        SupplierTransfer::query()->create(['transferred_on' => '2026-10-10', 'supplier_id' => $order->supplier_id, 'source_channel' => 'bank', 'amount_myr_sent' => 23900, 'fee_myr' => 0, 'currency' => 'IDR', 'amount_foreign_received' => '1000000']);

        $this->sendWebhook($this->suksesData($order))
            ->assertOk()
            ->assertJson(['message' => 'ok']);

        $order->refresh();
        $this->assertSame(DeliveryStatus::Delivered, $order->delivery_status);
        $this->assertSame('SN-999888', $order->supplier_ref);
        $this->assertNotNull($order->delivered_at);
        // The raw webhook `data` object is stored verbatim as the
        // supplier_response audit trail; its `price` is the real cost
        // (ADR-111), and platform profit is the residual against it.
        $this->assertSame('Sukses', $order->supplier_response['status']);
        $this->assertSame('SN-999888', $order->supplier_response['sn']);
        $this->assertSame(108, $order->real_cost_price_sen);   // Rp4,500 × 0.0239 = 107.55, half-up like the pool
        $this->assertSame(Order::COST_RATE_LANDED, $order->cost_rate);
        $this->assertSame(1000 - $order->real_cost_price_sen, $order->platform_profit);

        $this->assertDatabaseHas('ledger_entries', [
            'reference_type' => 'order',
            'reference_id' => $order->id,
            'type' => 'order_profit',
            'amount' => $order->platform_profit,
        ]);
    }

    /**
     * ADR-083 2026-12-04 addendum, decision 1: buyer_last_saldo carries no
     * time of its own, and callbacks arrive out of order, so it never writes
     * the polled balance; only a balance reading does.
     */
    public function test_a_sukses_callback_does_not_write_the_supplier_balance(): void
    {
        $order = $this->pendingOrder();
        $before = $this->digiflazzSupplier()->fresh()->balance;

        $this->sendWebhook($this->suksesData($order, ['buyer_last_saldo' => 1234]))->assertOk();

        $this->assertEquals($before, $this->digiflazzSupplier()->fresh()->balance);
        $this->assertSame(1234, $order->fresh()->supplier_response['buyer_last_saldo'], 'kept on the order as evidence');
    }

    /** ADR-098 — rc=44 (Saldo tidak cukup) has Terbentuk Transaksi=Tidak, genuinely retriable, so it stays a plain Failed. */
    public function test_a_gagal_callback_finalizes_the_pending_order_as_failed(): void
    {
        $order = $this->pendingOrder();

        $this->sendWebhook($this->suksesData($order, ['status' => 'Gagal', 'rc' => '44', 'message' => 'Saldo tidak cukup', 'sn' => null]))
            ->assertOk();

        $this->assertSame(DeliveryStatus::Failed, $order->fresh()->delivery_status);
        // The evidence carries the standard keys every reader shows (admin
        // "Latest supplier result", Order::deliveryRetryUnsafeWithSameReference),
        // and keeps the raw payload too.
        $this->assertSame('44', $order->fresh()->supplier_response['error_code']);
        $this->assertSame('Saldo tidak cukup', $order->fresh()->supplier_response['error_message']);
        $this->assertSame('44', $order->fresh()->supplier_response['rc']);
        $this->assertDatabaseMissing('ledger_entries', [
            'reference_id' => $order->id,
            'type' => 'order_profit',
        ]);
    }

    /**
     * ADR-098, reclassified by ADR-102 decision 4 — rc=02 "Transaksi
     * Gagal" has Terbentuk Transaksi=Ya: unsafe to resubmit the same
     * reference, but Digiflazz's own `status` field DID confirm the
     * outcome (Gagal) — a known result, not an ambiguous one. Now
     * routes straight to Failed (Issue Voucher immediately available),
     * superseding this test's own original ADR-098 expectation. Real
     * incident this originally fixed: order PG-JLOMUJ1H23NE — see
     * ADR-102's Context for why needs_review was the wrong landing
     * spot for a genuinely-known outcome.
     */
    public function test_a_terminal_rc_gagal_callback_finalizes_the_pending_order_as_failed(): void
    {
        $order = $this->pendingOrder();

        $this->sendWebhook($this->suksesData($order, ['status' => 'Gagal', 'rc' => '02', 'sn' => null]))
            ->assertOk();

        $this->assertSame(DeliveryStatus::Failed, $order->fresh()->delivery_status);
        $this->assertDatabaseMissing('ledger_entries', [
            'reference_id' => $order->id,
            'type' => 'order_profit',
        ]);
    }

    public function test_a_still_pending_status_is_acknowledged_without_finalizing(): void
    {
        $order = $this->pendingOrder();

        $this->sendWebhook($this->suksesData($order, ['status' => 'Pending', 'rc' => '03']))
            ->assertOk()
            ->assertJson(['message' => 'acknowledged']);

        $this->assertSame(DeliveryStatus::Pending, $order->fresh()->delivery_status);
    }

    public function test_a_create_event_is_handled_the_same_as_update(): void
    {
        $order = $this->pendingOrder();

        $this->sendWebhook($this->suksesData($order), ['event' => 'create'])->assertOk();

        $this->assertSame(DeliveryStatus::Delivered, $order->fresh()->delivery_status);
    }

    public function test_a_resend_event_is_ignored(): void
    {
        $order = $this->pendingOrder();

        $this->sendWebhook($this->suksesData($order), ['event' => 'resend'])
            ->assertOk()
            ->assertJson(['message' => 'ignored']);

        $this->assertSame(DeliveryStatus::Pending, $order->fresh()->delivery_status);
    }

    public function test_a_second_delivery_of_the_same_callback_is_a_no_op(): void
    {
        $order = $this->pendingOrder();

        $this->sendWebhook($this->suksesData($order))->assertOk();
        $this->sendWebhook($this->suksesData($order))
            ->assertOk()
            ->assertJson(['message' => 'already finalized']);

        // Exactly one profit credit, not two.
        $this->assertSame(1, LedgerEntry::query()
            ->where('reference_id', $order->id)
            ->where('type', 'order_profit')
            ->where('owner_type', 'platform')
            ->count());
    }

    public function test_a_webhook_after_the_reconcile_poll_already_finalized_the_order_is_a_no_op(): void
    {
        $order = $this->pendingOrder();

        // The poll backup (CheckSupplierDeliveryJob) got there first.
        app(OrderFulfillmentService::class)->finalizePendingDelivery(
            $order,
            SupplierOutcome::Success,
            'SN-FROM-POLL',
            ['status' => 'Sukses'],
        );

        $this->sendWebhook($this->suksesData($order))
            ->assertOk()
            ->assertJson(['message' => 'already finalized']);

        $order->refresh();
        $this->assertSame(DeliveryStatus::Delivered, $order->delivery_status);
        $this->assertSame('SN-FROM-POLL', $order->supplier_ref);
        $this->assertSame(1, LedgerEntry::query()
            ->where('reference_id', $order->id)
            ->where('type', 'order_profit')
            ->where('owner_type', 'platform')
            ->count());
    }

    public function test_a_bad_signature_is_rejected_401(): void
    {
        $order = $this->pendingOrder();

        $this->sendWebhook($this->suksesData($order), ['secret' => 'wrong-secret'])
            ->assertStatus(401);

        $this->assertSame(DeliveryStatus::Pending, $order->fresh()->delivery_status);
    }

    public function test_a_missing_signature_header_is_rejected_401(): void
    {
        $order = $this->pendingOrder();

        $this->sendWebhook($this->suksesData($order), ['no_signature' => true])
            ->assertStatus(401);
    }

    public function test_a_signed_request_from_an_ip_outside_the_allowlist_is_still_processed(): void
    {
        // ADR-069 stress-test Q1 — the IP allowlist is a soft signal
        // (log only), never a gate: the signature is the real auth and
        // `$request->ip()` becomes an edge IP behind any proxy/CDN.
        $order = $this->pendingOrder();

        $this->sendWebhook($this->suksesData($order), ['ip' => '203.0.113.9'])->assertOk();

        $this->assertSame(DeliveryStatus::Delivered, $order->fresh()->delivery_status);
    }

    public function test_an_empty_webhook_ips_config_disables_the_ip_check(): void
    {
        config()->set('services.digiflazz.webhook_ips', []);
        $order = $this->pendingOrder();

        $this->sendWebhook($this->suksesData($order), ['ip' => '198.51.100.7'])->assertOk();

        $this->assertSame(DeliveryStatus::Delivered, $order->fresh()->delivery_status);
    }

    public function test_a_callback_is_rejected_503_when_no_webhook_secret_is_configured(): void
    {
        $this->digiflazzSupplier(['webhook_secret' => '']);
        $order = $this->pendingOrder();

        $this->sendWebhook($this->suksesData($order))->assertStatus(503);
    }

    public function test_an_unknown_ref_id_is_404(): void
    {
        $this->digiflazzSupplier();

        $this->sendWebhook($this->suksesData($this->pendingOrder(), ['ref_id' => 'REF-DOES-NOT-EXIST']))
            ->assertStatus(404);
    }

    public function test_a_callback_for_an_order_on_another_supplier_is_rejected_409(): void
    {
        $gamevion = Supplier::query()->create([
            'name' => 'Gamevion', 'slug' => 'gamevion', 'currency' => 'MYR', 'api_config' => [],
        ]);
        $this->digiflazzSupplier();
        $order = $this->pendingOrder(['supplier_id' => $gamevion->id, 'reference_number' => 'REF-GV-1']);

        $this->sendWebhook($this->suksesData($order))->assertStatus(409);

        $this->assertSame(DeliveryStatus::Pending, $order->fresh()->delivery_status);
    }

    public function test_a_buyer_sku_code_mismatch_is_rejected_409(): void
    {
        $order = $this->pendingOrder();

        $this->sendWebhook($this->suksesData($order, ['buyer_sku_code' => 'some-other-sku']))
            ->assertStatus(409);

        $this->assertSame(DeliveryStatus::Pending, $order->fresh()->delivery_status);
    }

    /**
     * Regression: found in prod 2026-09-15 — Digiflazz's `update` event
     * lowercases buyer_sku_code even though `supplier_product_ref` (and
     * their own `create` event) is uppercase. An exact `!==` compare
     * rejected every real `update` callback, stranding delivery_status
     * at Pending until the ~10-min reconcile poll caught up.
     */
    public function test_a_differently_cased_buyer_sku_code_still_matches(): void
    {
        $order = $this->pendingOrder(['supplier_product_ref' => 'MLBB_MY_14_PG1']);

        $this->sendWebhook($this->suksesData($order, ['buyer_sku_code' => 'mlbb_my_14_pg1']))
            ->assertOk()
            ->assertJson(['message' => 'ok']);

        $this->assertSame(DeliveryStatus::Delivered, $order->fresh()->delivery_status);
    }

    /**
     * ADR-094 decision 7 (Phase 3b) / ADR-103 decision 1: a combo leg's
     * ref_id is its own stored `reference_number` (not derived/parsed
     * off the order's) — resolved via a direct OrderDeliveryLeg lookup,
     * then routed through finalizePendingDeliveryLeg() re-scoped to the
     * leg's own component package, never the order's own (null)
     * supplier fields. The stored value still matches what a real
     * attemptLeg() call would have produced on first attempt
     * (`{order.reference_number}-L{leg_number}`), same as decision 1's
     * backfill.
     */
    private function comboOrderWithPendingLeg(array $overrides = []): array
    {
        $supplier = $this->digiflazzSupplier();
        $game = Game::query()->create(['name' => 'MLBB Combo Test', 'slug' => 'mlbb-combo-test-'.uniqid()]);
        $component = Package::query()->create([
            'game_id' => $game->id, 'name' => 'Component', 'denomination' => 100,
            'cost_price' => 500, 'standard_selling_price' => 600, 'markup_percent' => 20,
            'supplier_id' => $supplier->id, 'supplier_package_ref' => 'dgf-combo-leg-sku',
        ]);
        $combo = Package::query()->create([
            'game_id' => $game->id, 'name' => 'Combo', 'is_combo' => true,
            'denomination' => 100, 'cost_price' => 500, 'standard_selling_price' => 600, 'markup_percent' => 20,
        ]);
        $combo->components()->attach($component->id, ['quantity' => 1, 'sort_order' => 0]);

        $order = Order::query()->create(array_merge(['placed_via' => 'storefront',
            'affiliate_id' => $this->primaryAffiliate()->id,
            'order_number' => 'KRS-DGF-COMBO-1',
            'reference_number' => 'REF-DGF-COMBO-1',
            'customer_email' => 'buyer@example.com',
            'game_id' => $game->id,
            'package_id' => $combo->id,
            'player_id' => '900000001',
            'server_id' => '1234',
            'supplier_id' => null,
            'supplier_product_ref' => null,
            'cost_price' => 500,
            'standard_selling_price' => 600,
            'selling_price' => 700,
            'transaction_fee' => 100,
            'final_amount' => 800,
            'platform_profit' => 100,
            'affiliate_profit' => 0,
            'payment_status' => PaymentStatus::Paid->value,
            'delivery_status' => DeliveryStatus::Pending->value,
        ], $overrides));

        $leg = OrderDeliveryLeg::query()->create([
            'order_id' => $order->id,
            'component_package_id' => $component->id,
            'supplier_id' => $supplier->id,
            'leg_number' => 1,
            'reference_number' => $order->reference_number.'-L1',
            'status' => DeliveryStatus::Pending->value,
        ]);

        return [$order, $leg, $component];
    }

    public function test_a_sukses_callback_for_a_combo_leg_finalizes_that_leg_and_the_order(): void
    {
        [$order, $leg, $component] = $this->comboOrderWithPendingLeg();

        $this->sendWebhook([
            'ref_id' => $order->reference_number.'-L1',
            'customer_no' => '900000001.1234',
            'buyer_sku_code' => $component->supplier_package_ref,
            'status' => 'Sukses',
            'rc' => '00',
            'sn' => 'SN-COMBO-LEG-1',
            'price' => 480,
            'buyer_last_saldo' => 3200,
        ])->assertOk()->assertJson(['message' => 'ok']);

        $leg->refresh();
        $this->assertSame(DeliveryStatus::Delivered, $leg->status);
        $this->assertSame('SN-COMBO-LEG-1', $leg->supplier_reference);
        $this->assertSame(DeliveryStatus::Delivered, $order->fresh()->delivery_status);

        $this->assertDatabaseHas('supplier_ledger_entries', [
            'reference_type' => 'order_delivery_leg',
            'reference_id' => $leg->id,
        ]);
    }

    /** ADR-098 — rc=44 is genuinely retriable (Terbentuk Transaksi=Tidak), so it stays a plain Failed. */
    public function test_a_gagal_callback_for_a_combo_leg_finalizes_that_leg_as_failed(): void
    {
        [$order, $leg] = $this->comboOrderWithPendingLeg();
        $component = $leg->componentPackage;

        $this->sendWebhook([
            'ref_id' => $order->reference_number.'-L1',
            'customer_no' => '900000001.1234',
            'buyer_sku_code' => $component->supplier_package_ref,
            'status' => 'Gagal',
            'rc' => '44',
            'message' => 'Saldo tidak cukup',
        ])->assertOk();

        $this->assertSame(DeliveryStatus::Failed, $leg->fresh()->status);
        $this->assertSame('Saldo tidak cukup', $leg->fresh()->failure_reason);
        // Sole leg, all-Failed — clean retryable Failed, not needs_review.
        $this->assertSame(DeliveryStatus::Failed, $order->fresh()->delivery_status);
    }

    /**
     * ADR-098, reclassified by ADR-102 decision 4/8 — rc=02 has
     * Terbentuk Transaksi=Ya (unsafe to resubmit), but Digiflazz's own
     * `status` field confirmed the outcome, so this leg (and, being the
     * sole leg here, the whole order) now lands on Failed instead of
     * needs_review — no new per-leg infra needed, this falls straight
     * out of decision 4's split-flag routing.
     */
    public function test_a_terminal_rc_gagal_callback_for_a_combo_leg_finalizes_that_leg_as_failed(): void
    {
        [$order, $leg] = $this->comboOrderWithPendingLeg();
        $component = $leg->componentPackage;

        $this->sendWebhook([
            'ref_id' => $order->reference_number.'-L1',
            'customer_no' => '900000001.1234',
            'buyer_sku_code' => $component->supplier_package_ref,
            'status' => 'Gagal',
            'rc' => '02',
            'message' => 'Transaksi Gagal',
        ])->assertOk();

        $this->assertSame(DeliveryStatus::Failed, $leg->fresh()->status);
        $this->assertSame('Transaksi Gagal', $leg->fresh()->failure_reason);
        $this->assertSame(DeliveryStatus::Failed, $order->fresh()->delivery_status);
    }

    public function test_a_combo_leg_sku_mismatch_is_rejected_409(): void
    {
        [$order, $leg] = $this->comboOrderWithPendingLeg();

        $this->sendWebhook([
            'ref_id' => $order->reference_number.'-L1',
            'buyer_sku_code' => 'wrong-sku',
            'status' => 'Sukses',
            'sn' => 'SN-X',
        ])->assertStatus(409);

        $this->assertSame(DeliveryStatus::Pending, $leg->fresh()->status);
    }

    /**
     * Regression: same prod 2026-09-15 bug as the plain-order case above,
     * re-scoped to a combo leg's own component package ref.
     */
    public function test_a_differently_cased_combo_leg_buyer_sku_code_still_matches(): void
    {
        [$order, $leg, $component] = $this->comboOrderWithPendingLeg();
        $component->update(['supplier_package_ref' => 'MLBB_MY_14_PG1']);

        $this->sendWebhook([
            'ref_id' => $order->reference_number.'-L1',
            'customer_no' => '900000001.1234',
            'buyer_sku_code' => 'mlbb_my_14_pg1',
            'status' => 'Sukses',
            'rc' => '00',
            'sn' => 'SN-COMBO-LEG-CASE',
            'buyer_last_saldo' => 3200,
        ])->assertOk()->assertJson(['message' => 'ok']);

        $this->assertSame(DeliveryStatus::Delivered, $leg->fresh()->status);
    }

    public function test_a_callback_for_a_nonexistent_leg_number_is_rejected_404(): void
    {
        [$order] = $this->comboOrderWithPendingLeg();

        $this->sendWebhook([
            'ref_id' => $order->reference_number.'-L99',
            'buyer_sku_code' => 'irrelevant',
            'status' => 'Sukses',
            'sn' => 'SN-X',
        ])->assertStatus(404);
    }

    public function test_a_duplicate_combo_leg_callback_is_acknowledged_without_double_crediting(): void
    {
        [$order, $leg, $component] = $this->comboOrderWithPendingLeg();
        $payload = [
            'ref_id' => $order->reference_number.'-L1',
            'buyer_sku_code' => $component->supplier_package_ref,
            'status' => 'Sukses',
            'sn' => 'SN-COMBO-LEG-1',
        ];

        $this->sendWebhook($payload)->assertOk();
        $this->sendWebhook($payload)->assertOk()->assertJson(['message' => 'already finalized']);

        $this->assertSame(1, LedgerEntry::query()->where('reference_id', $order->id)->where('type', 'order_profit')->where('owner_type', 'platform')->count());
    }

    /**
     * ADR-102 2026-10-05 addendum, decision 1: a Pending order aged out
     * to NeedsReview (decision 4 of the 2026-09-29 addendum) still gets
     * Digiflazz's late Sukses — it is finalized Delivered, not dropped.
     */
    public function test_a_late_sukses_on_a_needs_review_order_finalizes_it_as_delivered(): void
    {
        $order = $this->pendingOrder(['delivery_status' => DeliveryStatus::NeedsReview->value]);

        $this->sendWebhook($this->suksesData($order))->assertOk()->assertJson(['message' => 'ok']);

        $order->refresh();
        $this->assertSame(DeliveryStatus::Delivered, $order->delivery_status);
        $this->assertSame('SN-999888', $order->supplier_ref);
        $this->assertSame(1, LedgerEntry::query()->where('reference_id', $order->id)->where('type', 'order_profit')->where('owner_type', 'platform')->count());
    }

    /** Decision 6, same seam: a Digiflazz Gagal is final, so a NeedsReview order moves to Failed. */
    public function test_a_late_gagal_on_a_needs_review_order_finalizes_it_as_failed(): void
    {
        $order = $this->pendingOrder(['delivery_status' => DeliveryStatus::NeedsReview->value]);

        $this->sendWebhook($this->suksesData($order, ['status' => 'Gagal', 'rc' => '02', 'sn' => '']))
            ->assertOk()->assertJson(['message' => 'ok']);

        $this->assertSame(DeliveryStatus::Failed, $order->fresh()->delivery_status);
    }

    /**
     * Decision 2/3: Failed means Digiflazz itself said Gagal. A
     * contradicting Sukses never moves it — kept as evidence and logged.
     */
    public function test_a_sukses_for_a_failed_order_keeps_it_failed_and_records_the_evidence(): void
    {
        $order = $this->pendingOrder([
            'delivery_status' => DeliveryStatus::Failed->value,
            'supplier_response' => ['error_code' => '02', 'error_message' => 'Transaksi Gagal'],
        ]);

        $this->sendWebhook($this->suksesData($order))->assertOk()->assertJson(['message' => 'already finalized']);

        $order->refresh();
        $this->assertSame(DeliveryStatus::Failed, $order->delivery_status);
        $this->assertSame('02', $order->supplier_response['error_code']);
        $this->assertSame('Sukses', $order->lateSupplierResults()->sole()->payload['status']);
        $this->assertTrue(Order::query()->withLateSupplierResult()->whereKey($order->id)->exists());
        $this->assertSame(0, LedgerEntry::query()->where('reference_id', $order->id)->where('type', 'order_profit')->count());
    }

    public function test_a_gagal_for_a_delivered_order_keeps_it_delivered_and_records_the_evidence(): void
    {
        $order = $this->pendingOrder(['delivery_status' => DeliveryStatus::Delivered->value, 'supplier_ref' => 'SN-1']);

        $this->sendWebhook($this->suksesData($order, ['status' => 'Gagal', 'rc' => '02', 'sn' => '']))
            ->assertOk()->assertJson(['message' => 'already finalized']);

        $order->refresh();
        $this->assertSame(DeliveryStatus::Delivered, $order->delivery_status);
        $result = $order->lateSupplierResults()->sole();
        $this->assertSame(SupplierOutcome::Failure, $result->outcome);
        $this->assertSame('Gagal', $result->payload['status']);
        // A late Gagal means the player may lack the item: it never blocks compensation.
        $this->assertFalse(Order::query()->withLateSupplierResult()->whereKey($order->id)->exists());
    }

    /** A plain duplicate (Sukses on Delivered) is not a contradiction — no evidence written. */
    public function test_a_duplicate_sukses_on_a_delivered_order_writes_no_evidence(): void
    {
        $order = $this->pendingOrder(['delivery_status' => DeliveryStatus::Delivered->value, 'supplier_response' => ['status' => 'Sukses']]);

        $this->sendWebhook($this->suksesData($order))->assertOk()->assertJson(['message' => 'already finalized']);

        $this->assertSame(0, LateSupplierResult::query()->count());
    }

    /**
     * Decision 7: a late Sukses on a NeedsReview leg finalizes the leg,
     * and the roll-up leaves NeedsReview once every leg is final.
     */
    public function test_a_late_sukses_on_the_last_needs_review_combo_leg_delivers_the_order(): void
    {
        [$order, $leg, $component] = $this->comboOrderWithPendingLeg(['delivery_status' => DeliveryStatus::NeedsReview->value]);
        $leg->update(['status' => DeliveryStatus::NeedsReview->value]);

        $this->sendWebhook([
            'ref_id' => $leg->reference_number,
            'buyer_sku_code' => $component->supplier_package_ref,
            'status' => 'Sukses',
            'sn' => 'SN-LATE-LEG',
            'price' => 480,
        ])->assertOk()->assertJson(['message' => 'ok']);

        $this->assertSame(DeliveryStatus::Delivered, $leg->fresh()->status);
        $this->assertSame(DeliveryStatus::Delivered, $order->fresh()->delivery_status);
        $this->assertSame(1, LedgerEntry::query()->where('reference_id', $order->id)->where('type', 'order_profit')->where('owner_type', 'platform')->count());
    }

    public function test_a_late_sukses_on_one_combo_leg_keeps_the_order_in_needs_review_while_another_leg_is_unresolved(): void
    {
        [$order, $leg, $component] = $this->comboOrderWithPendingLeg(['delivery_status' => DeliveryStatus::NeedsReview->value]);
        $leg->update(['status' => DeliveryStatus::NeedsReview->value]);
        $otherLeg = OrderDeliveryLeg::query()->create([
            'order_id' => $order->id,
            'component_package_id' => $component->id,
            'supplier_id' => $component->supplier_id,
            'leg_number' => 2,
            'reference_number' => $order->reference_number.'-L2',
            'status' => DeliveryStatus::NeedsReview->value,
        ]);

        $this->sendWebhook([
            'ref_id' => $leg->reference_number,
            'buyer_sku_code' => $component->supplier_package_ref,
            'status' => 'Sukses',
            'sn' => 'SN-LATE-LEG-1',
        ])->assertOk()->assertJson(['message' => 'ok']);

        $this->assertSame(DeliveryStatus::Delivered, $leg->fresh()->status);
        $this->assertSame(DeliveryStatus::NeedsReview, $otherLeg->fresh()->status);
        $this->assertSame(DeliveryStatus::NeedsReview, $order->fresh()->delivery_status);
        $this->assertSame(0, LedgerEntry::query()->where('reference_id', $order->id)->where('type', 'order_profit')->count());
    }

    /** Decision 7: a NeedsReview leg finalized while the other already failed lands on PartiallyDelivered. */
    public function test_a_late_sukses_on_a_needs_review_combo_leg_beside_a_failed_leg_is_partially_delivered(): void
    {
        [$order, $leg, $component] = $this->comboOrderWithPendingLeg(['delivery_status' => DeliveryStatus::NeedsReview->value]);
        $leg->update(['status' => DeliveryStatus::NeedsReview->value]);
        OrderDeliveryLeg::query()->create([
            'order_id' => $order->id,
            'component_package_id' => $component->id,
            'supplier_id' => $component->supplier_id,
            'leg_number' => 2,
            'reference_number' => $order->reference_number.'-L2',
            'status' => DeliveryStatus::Failed->value,
        ]);

        $this->sendWebhook([
            'ref_id' => $leg->reference_number,
            'buyer_sku_code' => $component->supplier_package_ref,
            'status' => 'Sukses',
            'sn' => 'SN-LATE-LEG-1',
        ])->assertOk();

        $this->assertSame(DeliveryStatus::PartiallyDelivered, $order->fresh()->delivery_status);
    }

    /** ADR-102 2026-11-15 addendum: a late Sukses on a Failed combo leg is kept, alerted once, and blocks compensation. */
    public function test_a_late_sukses_on_a_failed_combo_leg_is_recorded_and_alerted_once(): void
    {
        $this->fakeMail();
        [$order, $leg, $component] = $this->comboOrderWithPendingLeg(['delivery_status' => DeliveryStatus::Failed->value]);
        $leg->update(['status' => DeliveryStatus::Failed->value]);
        $data = ['ref_id' => $leg->reference_number, 'buyer_sku_code' => $component->supplier_package_ref, 'status' => 'Sukses', 'rc' => '00', 'sn' => 'SN-LATE', 'price' => 16102];

        $this->sendWebhook($data)->assertOk()->assertJson(['message' => 'already finalized']);
        $this->sendWebhook($data)->assertOk()->assertJson(['message' => 'already finalized']);

        $this->assertSame(DeliveryStatus::Failed, $leg->fresh()->status);
        $result = LateSupplierResult::query()->sole();
        $this->assertSame([$order->id, $leg->id, SupplierOutcome::Success, $leg->reference_number], [$result->order_id, $result->order_delivery_leg_id, $result->outcome, $result->supplier_reference]);
        $this->assertTrue(Order::query()->withLateSupplierResult()->whereKey($order->id)->exists());
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => str_contains($r['subject'], 'Late supplier result') && str_contains($r['html'], 'leg 1') && str_contains($r['html'], '16,102'));
    }

    public function test_a_late_gagal_on_a_delivered_combo_leg_is_recorded_and_alerted_without_blocking(): void
    {
        $this->fakeMail();
        [$order, $leg, $component] = $this->comboOrderWithPendingLeg(['delivery_status' => DeliveryStatus::Delivered->value]);
        $leg->update(['status' => DeliveryStatus::Delivered->value]);

        $this->sendWebhook(['ref_id' => $leg->reference_number, 'buyer_sku_code' => $component->supplier_package_ref, 'status' => 'Gagal', 'rc' => '02', 'price' => 16102])
            ->assertOk()->assertJson(['message' => 'already finalized']);

        $this->assertSame(DeliveryStatus::Delivered, $leg->fresh()->status);
        $this->assertSame(SupplierOutcome::Failure, LateSupplierResult::query()->sole()->outcome);
        $this->assertFalse(Order::query()->withLateSupplierResult()->whereKey($order->id)->exists());
        Http::assertSentCount(1);
    }

    /** The evidence used to live in supplier_response, which a resend rewrites whole. */
    public function test_the_evidence_survives_a_later_supplier_response_write(): void
    {
        $order = $this->pendingOrder(['delivery_status' => DeliveryStatus::Failed->value]);
        $this->sendWebhook($this->suksesData($order))->assertOk();

        $order->update(['supplier_response' => ['rc' => '03', 'status' => 'Pending']]);

        $this->assertTrue(Order::query()->withLateSupplierResult()->whereKey($order->id)->exists());
    }

    /** ADR-102 2026-11-24 addendum: an order sent under REF-OLD, now on REF-DGF-1. */
    private function orderWithSupersededReference(DeliveryStatus $status, string $oldSku = 'mlbb5'): Order
    {
        $order = $this->pendingOrder(['delivery_status' => $status->value]);
        SupplierReference::register($order->supplier_id, 'REF-OLD', $order->id, null, $oldSku);
        SupplierReference::register($order->supplier_id, 'REF-DGF-1', $order->id, null, 'mlbb5');

        return $order;
    }

    public function test_a_sukses_on_a_superseded_reference_of_a_delivered_order_is_kept_and_alerted_as_delivered_twice(): void
    {
        $this->fakeMail();
        $order = $this->orderWithSupersededReference(DeliveryStatus::Delivered);
        $data = $this->suksesData($order, ['ref_id' => 'REF-OLD', 'price' => 16102]);

        $this->sendWebhook($data)->assertOk()->assertJson(['message' => 'superseded reference']);
        $this->sendWebhook($data)->assertOk()->assertJson(['message' => 'superseded reference']);

        $this->assertSame(DeliveryStatus::Delivered, $order->fresh()->delivery_status);
        $result = LateSupplierResult::query()->sole();
        $this->assertSame([$order->id, null, SupplierOutcome::Success, 'REF-OLD'], [$result->order_id, $result->order_delivery_leg_id, $result->outcome, $result->supplier_reference]);
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => str_contains($r['subject'], 'Late supplier result') && str_contains($r['html'], 'delivered twice') && str_contains($r['html'], '-16,102'));
    }

    public function test_a_sukses_on_a_superseded_reference_of_a_failed_order_holds_its_refunds(): void
    {
        $this->fakeMail();
        $order = $this->orderWithSupersededReference(DeliveryStatus::Failed);

        $this->sendWebhook($this->suksesData($order, ['ref_id' => 'REF-OLD']))->assertOk()->assertJson(['message' => 'superseded reference']);

        $this->assertSame(DeliveryStatus::Failed, $order->fresh()->delivery_status);
        $this->assertTrue(Order::query()->withLateSupplierResult()->whereKey($order->id)->exists());
        Http::assertSent(fn ($r) => str_contains($r['html'], 'an earlier reference REF-OLD') && str_contains($r['html'], 'before any refund'));
    }

    public function test_a_sukses_on_a_superseded_reference_while_the_order_is_in_flight_is_alerted_at_once(): void
    {
        $this->fakeMail();
        $order = $this->orderWithSupersededReference(DeliveryStatus::Pending);

        $this->sendWebhook($this->suksesData($order, ['ref_id' => 'REF-OLD']))->assertOk()->assertJson(['message' => 'superseded reference']);

        $this->assertSame(DeliveryStatus::Pending, $order->fresh()->delivery_status);
        $this->assertSame(1, LateSupplierResult::query()->count());
        Http::assertSent(fn ($r) => str_contains($r['html'], 'No further automatic attempt will be sent'));
    }

    public function test_a_gagal_on_a_superseded_reference_is_acknowledged_without_evidence(): void
    {
        $this->fakeMail();
        $order = $this->orderWithSupersededReference(DeliveryStatus::Delivered);

        $this->sendWebhook($this->suksesData($order, ['ref_id' => 'REF-OLD', 'status' => 'Gagal', 'rc' => '02', 'sn' => '']))
            ->assertOk()->assertJson(['message' => 'superseded reference']);

        $this->assertSame(0, LateSupplierResult::query()->count());
        Http::assertNothingSent();
    }

    /** The SKU is the one sent with that reference: a resend may have moved the order to another package. */
    public function test_a_superseded_reference_is_matched_against_the_sku_it_was_sent_with(): void
    {
        $order = $this->orderWithSupersededReference(DeliveryStatus::Delivered, 'mlbb3');

        $this->sendWebhook($this->suksesData($order, ['ref_id' => 'REF-OLD']))->assertStatus(409);
        $this->sendWebhook($this->suksesData($order, ['ref_id' => 'REF-OLD', 'buyer_sku_code' => 'MLBB3']))->assertOk();

        $this->assertSame(1, LateSupplierResult::query()->count());
    }

    public function test_a_sukses_on_a_superseded_combo_leg_reference_is_kept_against_the_leg(): void
    {
        $this->fakeMail();
        [$order, $leg, $component] = $this->comboOrderWithPendingLeg(['delivery_status' => DeliveryStatus::Delivered->value]);
        $leg->update(['status' => DeliveryStatus::Delivered->value, 'reference_number' => 'REF-DGF-COMBO-1-L1-NEW']);
        SupplierReference::register($leg->supplier_id, 'REF-DGF-COMBO-1-L1', $order->id, $leg->id, $component->supplier_package_ref);

        $this->sendWebhook(['ref_id' => 'REF-DGF-COMBO-1-L1', 'buyer_sku_code' => $component->supplier_package_ref, 'status' => 'Sukses', 'rc' => '00', 'sn' => 'SN-OLD', 'price' => 100])
            ->assertOk()->assertJson(['message' => 'superseded reference']);

        $result = LateSupplierResult::query()->sole();
        $this->assertSame([$order->id, $leg->id, 'REF-DGF-COMBO-1-L1'], [$result->order_id, $result->order_delivery_leg_id, $result->supplier_reference]);
        $this->assertSame(DeliveryStatus::Delivered, $leg->fresh()->status);
        Http::assertSent(fn ($r) => str_contains($r['html'], 'delivered twice') && str_contains($r['html'], 'leg 1'));
    }

    private function fakeMail(): void
    {
        config(['services.resend.api_key' => 're_test_key', 'services.resend.base_url' => 'http://mail.test']);
        Http::fake(['mail.test/*' => Http::response(['success' => true])]);
        AdminUser::factory()->create(['email' => 'boss@example.test', 'is_active' => true]);
    }
}
