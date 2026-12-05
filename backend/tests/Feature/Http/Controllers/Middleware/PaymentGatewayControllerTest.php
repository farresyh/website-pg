<?php

namespace Tests\Feature\Http\Controllers\Middleware;

use App\Models\AdminUser;
use App\Models\PaymentGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * ADR-110 PR-C — CHIP credential `.env`→DB migration.
 */
class PaymentGatewayControllerTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsAdmin(): AdminUser
    {
        $admin = AdminUser::factory()->create(['role' => 'super_admin']);
        $this->actingAsSteppedUp($admin);

        return $admin;
    }

    public function test_index_never_leaks_secret_key_and_reports_status(): void
    {
        $this->actingAsAdmin();
        PaymentGateway::query()->create([
            'gateway_key' => 'chip',
            'api_config' => ['secret_key' => 'sk_live_super_secret', 'brand_id' => 'brand-uuid-123', 'base_url' => 'https://gate.chip-in.asia/api/v1'],
        ]);

        $response = $this->getJson('/api/middleware/payment-gateways')->assertOk();

        $response->assertJsonMissing(['api_config']);
        $body = $response->json();
        $this->assertStringNotContainsString('sk_live_super_secret', $response->getContent());
        $this->assertSame('chip', $body[0]['gateway_key']);
        $this->assertTrue($body[0]['has_credentials']);
        $this->assertSame(['secret_key'], $body[0]['configured_secret_keys']);
        $this->assertSame('brand-uuid-123', $body[0]['visible_config']['brand_id']);
        $this->assertSame('https://gate.chip-in.asia/api/v1', $body[0]['visible_config']['base_url']);
        $this->assertArrayNotHasKey('secret_key', $body[0]['visible_config']);
    }

    public function test_update_creates_the_row_when_it_does_not_exist_yet(): void
    {
        $this->actingAsAdmin();
        Http::fake(['gate.chip-in.asia/*' => Http::response('"pem-key"', 200)]);

        $this->assertSame(0, PaymentGateway::query()->count());

        $response = $this->putJson('/api/middleware/payment-gateways/chip', [
            'api_config' => ['secret_key' => 'sk_live_new', 'brand_id' => 'brand-uuid-123', 'base_url' => 'https://gate.chip-in.asia/api/v1'],
        ])->assertOk();

        $this->assertSame(1, PaymentGateway::query()->count());
        $gateway = PaymentGateway::query()->where('gateway_key', 'chip')->first();
        $this->assertSame('sk_live_new', $gateway->api_config['secret_key']);
        $this->assertTrue($response->json('connection_probe.connection_ok'));
    }

    /**
     * ADR-046 decision 3's own discipline, mirrored here: a blank/omitted
     * secret in the request must never be read as "clear it" — only
     * the keys actually present in the request overwrite their
     * counterpart, every other existing key survives.
     */
    public function test_update_merges_onto_the_existing_config_without_clearing_untouched_keys(): void
    {
        $this->actingAsAdmin();
        Http::fake(['gate.chip-in.asia/*' => Http::response('"pem-key"', 200)]);

        PaymentGateway::query()->create([
            'gateway_key' => 'chip',
            'api_config' => ['secret_key' => 'sk_live_old', 'brand_id' => 'brand-uuid-123', 'base_url' => 'https://gate.chip-in.asia/api/v1'],
        ]);

        $this->putJson('/api/middleware/payment-gateways/chip', [
            'api_config' => ['brand_id' => 'brand-uuid-456'],
        ])->assertOk();

        $gateway = PaymentGateway::query()->where('gateway_key', 'chip')->first();
        $this->assertSame('sk_live_old', $gateway->api_config['secret_key']);
        $this->assertSame('brand-uuid-456', $gateway->api_config['brand_id']);
        $this->assertSame('https://gate.chip-in.asia/api/v1', $gateway->api_config['base_url']);
    }

    public function test_update_probes_the_connection_against_the_just_saved_config(): void
    {
        $this->actingAsAdmin();
        Http::fake(['gate.chip-in.asia/*' => Http::response(null, 401)]);

        $response = $this->putJson('/api/middleware/payment-gateways/chip', [
            'api_config' => ['secret_key' => 'sk_bad', 'brand_id' => 'brand-uuid-123', 'base_url' => 'https://gate.chip-in.asia/api/v1'],
        ])->assertOk();

        $this->assertFalse($response->json('connection_probe.connection_ok'));
        $this->assertSame('HTTP 401', $response->json('connection_probe.error'));

        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer sk_bad')
            && $request->url() === 'https://gate.chip-in.asia/api/v1/public_key/');
    }

    public function test_update_reports_connection_not_ok_when_no_secret_key_is_configured(): void
    {
        $this->actingAsAdmin();

        $response = $this->putJson('/api/middleware/payment-gateways/chip', [
            'api_config' => ['brand_id' => 'brand-uuid-123'],
        ])->assertOk();

        $this->assertFalse($response->json('connection_probe.connection_ok'));
        Http::assertNothingSent();
    }

    /** ADR-022 2026-12-04 addendum, decision 18: the adapter's declaration drives the screen. */
    public function test_index_lists_each_declared_gateway_with_its_fields_before_any_save(): void
    {
        $this->actingAsAdmin();

        $body = $this->getJson('/api/middleware/payment-gateways')->assertOk()->json();

        $this->assertSame('chip', $body[0]['gateway_key']);
        $this->assertFalse($body[0]['has_credentials']);
        $this->assertSame(['secret_key', 'brand_id', 'base_url'], array_column($body[0]['fields'], 'key'));
        $this->assertTrue($body[0]['fields'][0]['secret']);
    }

    public function test_a_gateway_with_no_declaration_answers_404(): void
    {
        $this->actingAsAdmin();

        $this->putJson('/api/middleware/payment-gateways/nope', ['api_config' => ['secret_key' => 'x']])->assertNotFound();
        $this->assertSame(0, PaymentGateway::query()->count());
    }

    public function test_only_declared_fields_are_stored(): void
    {
        $this->actingAsAdmin();
        Http::fake(['*' => Http::response(['ok' => true])]);

        $this->putJson('/api/middleware/payment-gateways/chip', [
            'api_config' => ['secret_key' => 'sk', 'brand_id' => 'b', 'injected' => 'nope'],
        ])->assertOk();

        $this->assertSame(['secret_key' => 'sk', 'brand_id' => 'b'], PaymentGateway::query()->firstOrFail()->api_config);
    }

    /** ADR-022 2026-12-04 addendum, decision 25. */
    public function test_settlement_alert_days_default_to_3_and_can_be_set_before_any_credential(): void
    {
        $this->actingAsAdmin();

        $this->assertSame(3, collect($this->getJson('/api/middleware/payment-gateways')->json())->firstWhere('gateway_key', 'chip')['settlement_alert_days']);

        $this->patchJson('/api/middleware/payment-gateways/chip/settlement-alert', ['settlement_alert_days' => 5])
            ->assertOk()->assertJsonPath('settlement_alert_days', 5)->assertJsonPath('has_credentials', false);
        $this->assertSame(5, PaymentGateway::settlementAlertDays('chip'));

        $this->patchJson('/api/middleware/payment-gateways/chip/settlement-alert', ['settlement_alert_days' => 0])->assertUnprocessable();
        $this->patchJson('/api/middleware/payment-gateways/nope/settlement-alert', ['settlement_alert_days' => 5])->assertNotFound();
    }
}
