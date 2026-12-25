<?php

namespace Tests\Feature\Http\Controllers\Middleware;

use App\Models\AdminUser;
use App\Models\DeactivationLog;
use App\Models\Game;
use App\Models\Order;
use App\Models\Package;
use App\Models\PackageReactivationLog;
use App\Models\Supplier;
use App\Services\Supplier\SupplierAdapter;
use App\Services\Supplier\SupplierOrderRequest;
use App\Services\Supplier\SupplierResponse;
use App\Services\Supplier\SupplierStatusCheckRequest;
use App\Services\Supplier\ValidationNotSupportedException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SupplierControllerTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsAdmin(): AdminUser
    {
        $admin = AdminUser::factory()->create(['role' => 'super_admin']);
        $this->actingAsSteppedUp($admin);

        return $admin;
    }

    private function supplier(array $overrides = []): Supplier
    {
        return Supplier::query()->create(array_merge([
            'name' => 'Gamevion',
            'slug' => 'gamevion',
            'api_config' => [],
            'currency' => 'MYR',
        ], $overrides));
    }

    private function fakeAdapter(bool $success = true, array $data = ['balance' => 5000], string $errorCode = 'SERVER_ERROR'): SupplierAdapter
    {
        return new class($success, $data, $errorCode) implements SupplierAdapter
        {
            public function __construct(private bool $success, private array $data, private string $errorCode) {}

            public function checkBalance(): SupplierResponse
            {
                return $this->success
                    ? SupplierResponse::success($this->data)
                    : SupplierResponse::failure($this->errorCode, 'supplier down', $this->errorCode === 'SERVER_ERROR');
            }

            public function listProducts(): SupplierResponse
            {
                return SupplierResponse::success([]);
            }

            public function createOrder(SupplierOrderRequest $request): SupplierResponse
            {
                return SupplierResponse::success([]);
            }

            public function checkStatus(SupplierStatusCheckRequest $request): SupplierResponse
            {
                return SupplierResponse::success([]);
            }

            public function validatePlayer(string $playerId, ?string $serverId): SupplierResponse
            {
                throw new ValidationNotSupportedException('not used');
            }
        };
    }

    public function test_index_never_leaks_api_config_and_reports_status(): void
    {
        $this->actingAsAdmin();
        $this->supplier(['api_config' => ['base_url' => 'https://gamevion.cloud', 'api_key' => 'secret-value', 'webhook_secret' => 'secret-hook']]);

        $response = $this->getJson('/api/middleware/suppliers')->assertOk();

        $response->assertJsonMissing(['api_config']);
        $body = $response->json()[0];
        $this->assertArrayNotHasKey('api_config', $body);
        $this->assertTrue($body['has_credentials']);
        $this->assertTrue($body['is_fully_configured']);
        $this->assertSame(['api_key', 'webhook_secret'], $body['configured_secret_keys']);
        $this->assertSame('closed', $body['circuit_state']);
        $this->assertSame(['packages' => 0, 'supplier_products' => 0, 'orders' => 0], $body['reference_counts']);
        $this->assertStringNotContainsString('secret-value', $response->getContent());

        // ADR-046 decision 3: non-secret keys (base_url) are
        // safe to expose so the Edit form can pre-fill them. ADR-069
        // decision 13 adds the optional low_balance_threshold (null
        // until set); ADR-083 decision 6 adds drift_threshold likewise, ADR-015's 2026-10-17 addendum price_sync_stale_alert_minutes, ADR-134 the transfer spread band.
        $this->assertSame(
            ['base_url' => 'https://gamevion.cloud', 'games' => null, 'low_balance_threshold' => null, 'drift_threshold' => null, 'balance_reading_minutes' => null, 'price_sync_stale_alert_minutes' => null, 'transfer_spread_min_pct' => null, 'transfer_spread_max_pct' => null, 'topup_cover_hours' => null, 'urgent_cover_hours' => null, 'buffer_margin_pct' => null, 'price_drop_hold_pct' => null, 'price_hold_hours' => null, 'mass_swing_limit' => null, 'cutoff_buffer_minutes' => null, 'resale_min_wait_minutes' => null, 'status_breaker_pct' => null],
            $body['visible_config'],
        );

        // ADR-137: Gamevion v2 has no sandbox mode, so no badge either way.
        $this->assertNull($body['is_sandbox']);
    }

    /**
     * Regression test, same 2026-08-28 finding as the refresh-balance
     * guard fix: has_credentials alone used to be what the "Configured"
     * badge read, which meant a supplier with only base_url saved
     * looked finished. is_fully_configured is the field that should
     * actually gate that badge, and configured_secret_keys must report
     * only the secret that's genuinely set, not every secret field.
     */
    public function test_index_reports_partial_configuration_accurately(): void
    {
        $this->actingAsAdmin();
        $this->supplier(['api_config' => ['webhook_secret' => 'secret-value']]);

        $body = $this->getJson('/api/middleware/suppliers')->assertOk()->json()[0];

        $this->assertTrue($body['has_credentials']);
        $this->assertFalse($body['is_fully_configured']);
        $this->assertSame(['webhook_secret'], $body['configured_secret_keys']);
    }

    public function test_available_drivers_lists_registered_adapters(): void
    {
        $this->actingAsAdmin();

        $response = $this->getJson('/api/middleware/suppliers/available-drivers')->assertOk();

        $this->assertContains('gamevion', $response->json());
        $this->assertContains('digiflazz', $response->json());
        $this->assertContains('manual', $response->json());
    }

    public function test_store_rejects_a_driver_with_no_registered_adapter(): void
    {
        $this->actingAsAdmin();

        $this->postJson('/api/middleware/suppliers', [
            'name' => 'Made Up Supplier',
            'driver' => 'made-up-supplier',
            'currency' => 'MYR',
        ])->assertStatus(422)->assertJsonValidationErrors('driver');
    }

    public function test_store_accepts_a_registered_adapter_driver(): void
    {
        $this->actingAsAdmin();

        $this->postJson('/api/middleware/suppliers', [
            'name' => 'Digiflazz',
            'driver' => 'digiflazz',
            'currency' => 'IDR',
        ])->assertCreated();

        $this->assertDatabaseHas('suppliers', ['slug' => 'digiflazz', 'driver' => 'digiflazz', 'funding_mode' => 'prepaid']);
    }

    public function test_update_status_toggles_is_active(): void
    {
        $this->actingAsAdmin();
        $supplier = $this->supplier(['is_active' => false]);

        $this->patchJson("/api/middleware/suppliers/{$supplier->id}/status", ['is_active' => true])
            ->assertOk()
            ->assertJsonPath('is_active', true);
    }

    /** ADR-137 decision 20: a new Base URL is a cutover; in-flight references must be settled first. */
    public function test_a_base_url_change_is_refused_while_the_supplier_has_unsettled_deliveries(): void
    {
        $this->actingAsAdmin();
        $supplier = $this->supplier(['api_config' => ['base_url' => 'https://api.gamevion.com', 'api_key' => 'old']]);
        $this->app->bind('supplier-adapter.gamevion', fn () => $this->fakeAdapter(true));
        $order = Order::query()->create(['placed_via' => 'storefront', 'affiliate_id' => $this->primaryAffiliate()->id,
            'order_number' => 'KRS-CUT-1', 'reference_number' => 'REF-CUT-1', 'customer_email' => 'b@example.com', 'player_id' => '1',
            'supplier_id' => $supplier->id, 'supplier_product_ref' => 'x', 'cost_price' => 1, 'standard_selling_price' => 1,
            'selling_price' => 1, 'transaction_fee' => 0, 'final_amount' => 1, 'platform_profit' => 0, 'affiliate_profit' => 0,
            'payment_status' => 'paid', 'delivery_status' => 'needs_review']);

        $this->putJson("/api/middleware/suppliers/{$supplier->id}", ['api_config' => ['base_url' => 'https://gamevion.cloud']])
            ->assertUnprocessable()->assertJsonValidationErrors('api_config.base_url');
        $this->assertSame('https://api.gamevion.com', $supplier->fresh()->api_config['base_url']);

        // A key rotation at the same URL is not a cutover.
        $this->putJson("/api/middleware/suppliers/{$supplier->id}", ['api_config' => ['api_key' => 'rotated']])->assertOk();

        $order->update(['delivery_status' => 'delivered']);
        $this->putJson("/api/middleware/suppliers/{$supplier->id}", ['api_config' => ['base_url' => 'https://gamevion.cloud']])->assertOk();
    }

    public function test_update_merges_api_config_instead_of_replacing_it(): void
    {
        $this->actingAsAdmin();
        $supplier = $this->supplier([
            'api_config' => ['base_url' => 'https://api.gamevion.com', 'bearer_token' => 'existing-secret', 'api_key' => 'existing-key', 'sandbox' => false],
        ]);
        // ADR-069 decision 11: an api_config change makes update() probe
        // the connection for real (via SupplierAdapterFactory) — every
        // sibling test below binds a fake adapter first; this one didn't,
        // so it was silently making a live network call to the real
        // api.gamevion.com and either failing or hanging on whatever
        // network the test happened to run on. Found 2026-09-29 when it
        // started timing out in CI instead of erroring fast.
        $this->app->bind('supplier-adapter.gamevion', fn () => $this->fakeAdapter(true));

        // Frontend never re-sends a secret it was never shown (SUPP-5) —
        // only the visible base_url/sandbox fields are resubmitted.
        $this->putJson("/api/middleware/suppliers/{$supplier->id}", [
            'api_config' => ['base_url' => 'https://api.gamevion.com/v2', 'sandbox' => true],
        ])->assertOk();

        $fresh = $supplier->fresh();
        $this->assertSame('https://api.gamevion.com/v2', $fresh->api_config['base_url']);
        $this->assertTrue($fresh->api_config['sandbox']);
        $this->assertSame('existing-secret', $fresh->api_config['bearer_token'], 'a secret not resubmitted must survive the update untouched');
        $this->assertSame('existing-key', $fresh->api_config['api_key']);
    }

    /**
     * ADR-067 decision 2: the edit form submits `category_whitelist`
     * comma-separated; it must land in api_config as a trimmed
     * string[], and a blank value as [] (not [""]).
     */
    public function test_update_normalizes_the_digiflazz_category_whitelist_to_an_array(): void
    {
        $this->actingAsAdmin();
        $supplier = $this->supplier([
            'slug' => 'digiflazz',
            'api_config' => ['base_url' => 'https://api.digiflazz.com', 'username' => 'u', 'api_key' => 'k'],
        ]);

        $this->putJson("/api/middleware/suppliers/{$supplier->id}", [
            'api_config' => ['category_whitelist' => 'Games, Voucher ,, '],
        ])->assertOk();

        $this->assertSame(['Games', 'Voucher'], $supplier->fresh()->api_config['category_whitelist']);

        $this->putJson("/api/middleware/suppliers/{$supplier->id}", [
            'api_config' => ['category_whitelist' => '  '],
        ])->assertOk();

        $this->assertSame([], $supplier->fresh()->api_config['category_whitelist']);
    }

    /**
     * ADR-067 decision 2: category_whitelist is optional — a digiflazz
     * row without it is still "fully configured" and its adapter still
     * binds.
     */
    public function test_digiflazz_without_a_category_whitelist_is_still_fully_configured(): void
    {
        $this->actingAsAdmin();
        $this->supplier([
            'slug' => 'digiflazz',
            'api_config' => [
                'base_url' => 'https://api.digiflazz.com', 'username' => 'u', 'api_key' => 'k',
                'testing' => false, 'customer_no_separator' => '',
            ],
        ]);

        $row = collect($this->getJson('/api/middleware/suppliers')->assertOk()->json())
            ->firstWhere('slug', 'digiflazz');

        $this->assertTrue($row['is_fully_configured']);
    }

    public function test_destroy_is_blocked_when_packages_reference_the_supplier(): void
    {
        $this->actingAsAdmin();
        $supplier = $this->supplier();
        $game = Game::query()->create(['name' => 'Free Fire', 'slug' => 'free-fire']);
        Package::query()->create([
            'game_id' => $game->id,
            'supplier_id' => $supplier->id,
            'name' => '100 Diamonds',
            'cost_price' => 1000,
            'standard_selling_price' => 1200,
            'markup_percent' => 20,
            'supplier_package_ref' => 'ref-'.uniqid(),
        ]);

        $this->deleteJson("/api/middleware/suppliers/{$supplier->id}")->assertStatus(422);
        $this->assertDatabaseHas('suppliers', ['id' => $supplier->id]);
    }

    public function test_destroy_succeeds_for_a_zero_reference_supplier(): void
    {
        $this->actingAsAdmin();
        $supplier = $this->supplier(['slug' => 'digiflazz', 'name' => 'Digiflazz']);

        $this->deleteJson("/api/middleware/suppliers/{$supplier->id}")->assertNoContent();
        $this->assertDatabaseMissing('suppliers', ['id' => $supplier->id]);
    }

    public function test_update_probes_the_connection_after_an_api_config_change(): void
    {
        $this->actingAsAdmin();
        $supplier = $this->supplier(['api_config' => ['base_url' => 'https://api.gamevion.com', 'bearer_token' => 'old', 'api_key' => 'old-k', 'sandbox' => false]]);
        $this->app->bind('supplier-adapter.gamevion', fn () => $this->fakeAdapter(true, ['balance' => 4242]));

        $response = $this->putJson("/api/middleware/suppliers/{$supplier->id}", [
            'api_config' => ['bearer_token' => 'rotated'],
        ])->assertOk();

        $response->assertJsonPath('connection_probe.connection_ok', true);
        $this->assertEquals(4242, $response->json('connection_probe.balance'));
        // The probe also refreshes the stored balance / last-tested marker.
        $this->assertEquals(4242, $supplier->fresh()->balance);
    }

    public function test_update_surfaces_a_failed_connection_probe_without_failing_the_save(): void
    {
        $this->actingAsAdmin();
        $supplier = $this->supplier(['api_config' => ['base_url' => 'https://api.gamevion.com', 'bearer_token' => 'old', 'api_key' => 'old-k', 'sandbox' => false]]);
        $this->app->bind('supplier-adapter.gamevion', fn () => $this->fakeAdapter(false));

        $response = $this->putJson("/api/middleware/suppliers/{$supplier->id}", [
            'api_config' => ['bearer_token' => 'rotated'],
        ])->assertOk();

        $response->assertJsonPath('connection_probe.connection_ok', false);
        $this->assertNotNull($response->json('connection_probe.error'));
        // The save still went through.
        $this->assertSame('rotated', $supplier->fresh()->api_config['bearer_token']);
    }

    public function test_update_probe_treats_a_breaker_open_result_as_not_a_credential_failure(): void
    {
        $this->actingAsAdmin();
        $supplier = $this->supplier(['api_config' => ['base_url' => 'https://api.gamevion.com', 'bearer_token' => 'old', 'api_key' => 'old-k', 'sandbox' => false]]);
        $this->app->bind('supplier-adapter.gamevion', fn () => $this->fakeAdapter(false, [], 'CIRCUIT_OPEN'));

        $response = $this->putJson("/api/middleware/suppliers/{$supplier->id}", [
            'api_config' => ['bearer_token' => 'rotated'],
        ])->assertOk();

        $response->assertJsonPath('connection_probe.connection_ok', false);
        $response->assertJsonPath('connection_probe.breaker_open', true);
        // The breaker case must NOT stamp last_test_result as a failure —
        // it says nothing about the credential just saved.
        $this->assertNull($supplier->fresh()->last_test_result);
    }

    public function test_update_without_an_api_config_change_does_not_probe(): void
    {
        $this->actingAsAdmin();
        $supplier = $this->supplier();

        $response = $this->putJson("/api/middleware/suppliers/{$supplier->id}", [
            'name' => 'Gamevion Renamed',
        ])->assertOk();

        $this->assertNull($response->json('connection_probe'));
    }

    /**
     * Item 130: an unreachable supplier used to escape the real adapter
     * chain as a ConnectionException and 500 the request. Real Gamevion
     * binding (breaker included), only the network faked.
     */
    public function test_refresh_balance_reports_an_unreachable_supplier_instead_of_a_500(): void
    {
        $this->actingAsAdmin();
        $supplier = $this->supplier(['balance' => 123.45, 'api_config' => ['base_url' => 'https://api.gamevion.com', 'bearer_token' => 't', 'api_key' => 'k', 'sandbox' => false]]);
        Http::fake(['*' => Http::failedConnection('cURL error 7: Failed to connect')]);

        $response = $this->postJson("/api/middleware/suppliers/{$supplier->id}/refresh-balance")->assertOk();

        $this->assertStringContainsString('CONNECTION_FAILED', $response->json('last_test_result'));
        $this->assertEquals(123.45, $response->json('balance'), 'a failed check keeps the last known balance');
    }

    public function test_refresh_balance_calls_the_live_adapter_and_stores_the_result(): void
    {
        $this->actingAsAdmin();
        $supplier = $this->supplier();
        $this->app->bind('supplier-adapter.gamevion', fn () => $this->fakeAdapter(true, ['balance' => 9999]));

        $response = $this->postJson("/api/middleware/suppliers/{$supplier->id}/refresh-balance")->assertOk();

        $response->assertJsonPath('last_test_result', 'success');
        $this->assertNotNull($response->json('last_tested_at'));
        $this->assertEquals(9999, $response->json('balance'));
    }

    /**
     * Found live 2026-11-05: /admin/balance swaps the refreshed row into
     * its table, and the bare model had no display_balance, so the page
     * crashed ("This page couldn't load") until a hard reload. Every
     * endpoint that answers with one supplier answers in index()'s shape.
     */
    public function test_single_supplier_responses_match_the_index_row_shape(): void
    {
        $this->actingAsAdmin();
        $supplier = $this->supplier(['balance' => 50]);
        $this->app->bind('supplier-adapter.gamevion', fn () => $this->fakeAdapter(true, ['balance' => 9999]));

        $indexKeys = array_keys($this->getJson('/api/middleware/suppliers')->assertOk()->json('0'));

        $refreshed = $this->postJson("/api/middleware/suppliers/{$supplier->id}/refresh-balance")->assertOk();
        $this->assertEqualsCanonicalizing($indexKeys, array_keys($refreshed->json()));
        $this->assertEquals(9999, $refreshed->json('display_balance'));
        $this->assertTrue($refreshed->json('is_api_backed'));

        $toggled = $this->patchJson("/api/middleware/suppliers/{$supplier->id}/status", ['is_active' => false])->assertOk();
        $this->assertEqualsCanonicalizing($indexKeys, array_keys($toggled->json()));
        $this->assertArrayNotHasKey('api_config', $toggled->json());

        $updated = $this->putJson("/api/middleware/suppliers/{$supplier->id}", ['name' => 'Renamed'])->assertOk();
        $this->assertEqualsCanonicalizing($indexKeys, array_keys($updated->json()));
    }

    public function test_refresh_balance_records_a_failure(): void
    {
        $this->actingAsAdmin();
        $supplier = $this->supplier();
        $this->app->bind('supplier-adapter.gamevion', fn () => $this->fakeAdapter(false));

        $response = $this->postJson("/api/middleware/suppliers/{$supplier->id}/refresh-balance")->assertOk();

        $this->assertStringContainsString('failed', $response->json('last_test_result'));
    }

    /**
     * Regression test for the real 2026-08-28 crash: a supplier row
     * with *some* api_config keys saved (e.g. base_url from a partial
     * Edit save) but not all of them used to bypass the old
     * empty()-only guard in SupplierServiceProvider::supplierApiConfig()
     * and crash with an uncaught "Undefined array key" deep inside the
     * adapter binding closure, instead of the clean 422 this asserts.
     * Deliberately does not rebind 'supplier-adapter.gamevion' — this
     * needs to exercise the real container binding, not a test fake.
     */
    public function test_refresh_balance_with_partially_configured_credentials_returns_a_clean_error(): void
    {
        $this->actingAsAdmin();
        $supplier = $this->supplier(['api_config' => ['base_url' => 'https://gamevion.cloud']]);

        $response = $this->postJson("/api/middleware/suppliers/{$supplier->id}/refresh-balance");

        $response->assertStatus(422);
        $this->assertStringContainsString('api_key', $response->json('errors.supplier.0'));
    }

    public function test_deactivate_all_turns_off_every_package_and_writes_audit_rows(): void
    {
        $admin = $this->actingAsAdmin();
        $supplier = $this->supplier();
        $game = Game::query()->create(['name' => 'Free Fire', 'slug' => 'free-fire']);
        $package = Package::query()->create([
            'game_id' => $game->id,
            'supplier_id' => $supplier->id,
            'name' => '100 Diamonds',
            'cost_price' => 1000,
            'standard_selling_price' => 1200,
            'markup_percent' => 20,
            'is_active' => true,
            'supplier_package_ref' => 'ref-'.uniqid(),
        ]);

        $this->patchJson("/api/middleware/suppliers/{$supplier->id}/packages/status", [
            'is_active' => false,
            'reason' => 'Gamevion delay reported by customers',
        ])->assertOk()->assertJson(['updated' => 1]);

        $package->refresh();
        $this->assertFalse($package->is_active);
        $this->assertSame('supplier_issue', $package->deactivated_reason);
        $this->assertNotNull($package->deactivated_at);

        $log = DeactivationLog::query()->where('package_id', $package->id)->first();
        $this->assertNotNull($log);
        $this->assertSame($admin->id, $log->admin_user_id);
        $this->assertSame('Gamevion delay reported by customers', $log->reason);
        $this->assertNull($log->price_sync_run_id);
    }

    public function test_deactivate_by_game_only_affects_the_scoped_game(): void
    {
        $this->actingAsAdmin();
        $supplier = $this->supplier();
        $affectedGame = Game::query()->create(['name' => 'Free Fire', 'slug' => 'free-fire']);
        $otherGame = Game::query()->create(['name' => 'MLBB', 'slug' => 'mlbb']);

        $affected = Package::query()->create([
            'game_id' => $affectedGame->id, 'supplier_id' => $supplier->id, 'name' => 'A',
            'cost_price' => 1000, 'standard_selling_price' => 1200, 'markup_percent' => 20, 'is_active' => true, 'supplier_package_ref' => 'ref-'.uniqid(),
        ]);
        $unaffected = Package::query()->create([
            'game_id' => $otherGame->id, 'supplier_id' => $supplier->id, 'name' => 'B',
            'cost_price' => 1000, 'standard_selling_price' => 1200, 'markup_percent' => 20, 'is_active' => true, 'supplier_package_ref' => 'ref-'.uniqid(),
        ]);

        $this->patchJson("/api/middleware/suppliers/{$supplier->id}/packages/status", [
            'is_active' => false,
            'game_id' => $affectedGame->id,
        ])->assertOk()->assertJson(['updated' => 1]);

        $this->assertFalse($affected->fresh()->is_active);
        $this->assertTrue($unaffected->fresh()->is_active);
    }

    public function test_reactivate_only_restores_packages_this_mechanism_turned_off(): void
    {
        $this->actingAsAdmin();
        $supplier = $this->supplier();
        $game = Game::query()->create(['name' => 'Free Fire', 'slug' => 'free-fire']);

        $bySupplierIssue = Package::query()->create([
            'game_id' => $game->id, 'supplier_id' => $supplier->id, 'name' => 'A',
            'cost_price' => 1000, 'standard_selling_price' => 1200, 'markup_percent' => 20, 'supplier_package_ref' => 'ref-'.uniqid(),
            'is_active' => false, 'deactivated_reason' => 'supplier_issue', 'deactivated_at' => now(),
        ]);
        $byPriceAnomaly = Package::query()->create([
            'game_id' => $game->id, 'supplier_id' => $supplier->id, 'name' => 'B',
            'cost_price' => 1000, 'standard_selling_price' => 1200, 'markup_percent' => 20, 'supplier_package_ref' => 'ref-'.uniqid(),
            'is_active' => false, 'deactivated_reason' => 'price_anomaly', 'deactivated_at' => now(),
        ]);

        $this->patchJson("/api/middleware/suppliers/{$supplier->id}/packages/status", [
            'is_active' => true,
        ])->assertOk()->assertJson(['updated' => 1]);

        $this->assertTrue($bySupplierIssue->fresh()->is_active);
        $this->assertNull($bySupplierIssue->fresh()->deactivated_reason);
        $this->assertFalse($byPriceAnomaly->fresh()->is_active, 'price_anomaly deactivations must not be swept up by a supplier-issue reactivate');
    }

    /**
     * ADR-046 addendum (2026-09-24) — this bulk endpoint used to bypass
     * combo cascade entirely (a raw mass update, not a per-row loop).
     */
    public function test_deactivate_all_cascades_onto_a_dependent_combo(): void
    {
        $admin = $this->actingAsAdmin();
        $supplier = $this->supplier();
        $game = Game::query()->create(['name' => 'Free Fire', 'slug' => 'free-fire']);
        $component = Package::query()->create([
            'game_id' => $game->id, 'supplier_id' => $supplier->id, 'name' => '100 Diamonds',
            'denomination' => 100, 'cost_price' => 1000, 'standard_selling_price' => 1200, 'markup_percent' => 20,
            'is_active' => true, 'supplier_package_ref' => 'ref-'.uniqid(),
        ]);
        $combo = Package::query()->create([
            'game_id' => $game->id, 'name' => 'Combo', 'is_combo' => true,
            'denomination' => 0, 'cost_price' => 0, 'standard_selling_price' => 0, 'markup_percent' => 0,
        ]);
        $combo->components()->attach($component->id, ['quantity' => 1, 'sort_order' => 0]);

        $this->patchJson("/api/middleware/suppliers/{$supplier->id}/packages/status", [
            'is_active' => false,
            'reason' => 'Supplier outage',
        ])->assertOk()->assertJson(['updated' => 1, 'updated_combos' => 1]);

        $combo->refresh();
        $this->assertFalse($combo->is_active);
        $this->assertSame('combo_component_deactivated', $combo->deactivated_reason);

        $log = DeactivationLog::query()->where('package_id', $combo->id)->firstOrFail();
        $this->assertSame($admin->id, $log->admin_user_id);
        $this->assertSame('Supplier outage', $log->reason);
    }

    public function test_reactivate_cascades_onto_a_dependent_combo_once_every_component_is_active(): void
    {
        $admin = $this->actingAsAdmin();
        $supplier = $this->supplier();
        $game = Game::query()->create(['name' => 'Free Fire', 'slug' => 'free-fire']);
        $component = Package::query()->create([
            'game_id' => $game->id, 'supplier_id' => $supplier->id, 'name' => '100 Diamonds',
            'denomination' => 100, 'cost_price' => 1000, 'standard_selling_price' => 1200, 'markup_percent' => 20,
            'supplier_package_ref' => 'ref-'.uniqid(),
            'is_active' => false, 'deactivated_reason' => 'supplier_issue', 'deactivated_at' => now(),
        ]);
        $combo = Package::query()->create([
            'game_id' => $game->id, 'name' => 'Combo', 'is_combo' => true,
            'denomination' => 0, 'cost_price' => 0, 'standard_selling_price' => 0, 'markup_percent' => 0,
            'is_active' => false, 'deactivated_reason' => 'combo_component_deactivated', 'deactivated_at' => now(),
        ]);
        $combo->components()->attach($component->id, ['quantity' => 1, 'sort_order' => 0]);

        $this->patchJson("/api/middleware/suppliers/{$supplier->id}/packages/status", [
            'is_active' => true,
        ])->assertOk()->assertJson(['updated' => 1, 'updated_combos' => 1]);

        $combo->refresh();
        $this->assertTrue($combo->is_active);
        $this->assertNull($combo->deactivated_reason);

        $log = PackageReactivationLog::query()->where('package_id', $combo->id)->firstOrFail();
        $this->assertSame('combo_components_all_active', $log->trigger);
        $this->assertSame($admin->id, $log->admin_user_id);
    }

    /** ADR-137 2026-11-05 decision 1: the games picker lists Gamevion's `gametopup` games. */
    public function test_the_gamevion_games_picker_lists_gamevions_gametopup_games(): void
    {
        $this->actingAsAdmin();
        $this->supplier(['api_config' => ['base_url' => 'https://gamevion.cloud', 'api_key' => 'gvk_x']]);
        Http::fake(['gamevion.cloud/api/games' => Http::response([
            ['code' => 'mlbb_sgmy', 'name' => 'Mobile Legends (Malaysia)', 'family' => 'Mobile Legends', 'region' => 'MY', 'kind' => 'gametopup'],
            ['code' => 'steam', 'name' => 'Steam', 'family' => 'Steam', 'kind' => 'giftcard'],
        ])]);

        $this->getJson('/api/middleware/suppliers/gamevion/games')
            ->assertOk()
            ->assertExactJson([['code' => 'mlbb_sgmy', 'name' => 'Mobile Legends (Malaysia)', 'family' => 'Mobile Legends', 'region' => 'MY']]);
    }

    public function test_the_games_picker_says_so_when_gamevion_cannot_answer(): void
    {
        $this->actingAsAdmin();
        $this->supplier(['api_config' => ['base_url' => 'https://gamevion.cloud', 'api_key' => 'gvk_x']]);
        Http::fake(['gamevion.cloud/api/games' => Http::response(['code' => 'unauthorized', 'message' => 'Invalid key'], 401)]);

        $this->getJson('/api/middleware/suppliers/gamevion/games')
            ->assertStatus(502)
            ->assertJsonPath('message', 'Gamevion did not return its games: Invalid key');
    }

    public function test_the_games_picker_needs_gamevion_configured_first(): void
    {
        $this->actingAsAdmin();
        $this->supplier();

        $this->getJson('/api/middleware/suppliers/gamevion/games')->assertStatus(422);
    }

    /** The chosen codes are saved as a list, like `category_whitelist`, and shown back to the form. */
    public function test_update_saves_the_chosen_gamevion_games_as_a_list(): void
    {
        $this->actingAsAdmin();
        $supplier = $this->supplier(['api_config' => ['base_url' => 'https://gamevion.cloud', 'api_key' => 'gvk_x']]);
        Http::fake(['gamevion.cloud/api/balance' => Http::response(['balance' => 0, 'username' => 'x'])]);

        $this->putJson("/api/middleware/suppliers/{$supplier->id}", ['api_config' => ['games' => ['mlbb_sgmy', ' hok ', '']]])
            ->assertOk()
            ->assertJsonPath('visible_config.games', ['mlbb_sgmy', 'hok']);

        $this->assertSame('gvk_x', $supplier->refresh()->api_config['api_key']);
    }

    /** ADR-147 decision 18: a number setting is blank (default), a number (0 included), or refused. */
    public function test_number_settings_are_validated_and_zero_is_kept(): void
    {
        $this->actingAsAdmin();
        $supplier = $this->supplier(['api_config' => ['base_url' => 'https://gamevion.cloud', 'api_key' => 'k', 'mass_swing_limit' => 'legacy typo']]);
        $this->app->bind('supplier-adapter.gamevion', fn () => $this->fakeAdapter(true));

        $this->putJson("/api/middleware/suppliers/{$supplier->id}", ['api_config' => ['cutoff_buffer_minutes' => '5 min']])
            ->assertUnprocessable()->assertJsonValidationErrors('api_config.cutoff_buffer_minutes');

        // Only the keys sent are checked, so a legacy value elsewhere never blocks a save.
        $this->putJson("/api/middleware/suppliers/{$supplier->id}", ['api_config' => ['cutoff_buffer_minutes' => ' 0 ', 'status_breaker_pct' => '']])->assertOk();

        $config = $supplier->refresh()->api_config;
        $this->assertSame(0, $config['cutoff_buffer_minutes']);
        $this->assertNull($config['status_breaker_pct']);
    }
}
