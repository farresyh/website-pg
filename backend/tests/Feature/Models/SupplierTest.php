<?php

namespace Tests\Feature\Models;

use App\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SupplierTest extends TestCase
{
    use RefreshDatabase;

    public function test_api_config_round_trips_through_the_encrypted_cast(): void
    {
        $supplier = Supplier::query()->create([
            'name' => 'Gamevion',
            'slug' => 'gamevion',
            'api_config' => [
                'base_url' => 'https://api.gamevion.com',
                'bearer_token' => 'secret-bearer-token',
                'api_key' => 'secret-api-key',
            ],
            'currency' => 'MYR',
        ]);

        $reloaded = Supplier::query()->findOrFail($supplier->id);

        $this->assertSame('secret-bearer-token', $reloaded->api_config['bearer_token']);
    }

    /**
     * SUPP-5: credentials are encrypted at rest — the raw DB column
     * must never contain the plaintext secret, only ciphertext.
     */
    public function test_api_config_is_actually_encrypted_in_the_database(): void
    {
        $supplier = Supplier::query()->create([
            'name' => 'Gamevion',
            'slug' => 'gamevion',
            'api_config' => ['bearer_token' => 'super-secret-token-value'],
            'currency' => 'MYR',
        ]);

        $rawValue = DB::table('suppliers')->where('id', $supplier->id)->value('api_config');

        $this->assertStringNotContainsString('super-secret-token-value', $rawValue);
    }

    /**
     * SUPP-5: never returned in full via any API response — defense
     * in depth so a future controller can't accidentally leak it via
     * a plain ->toArray()/->toJson() call.
     */
    public function test_api_config_is_hidden_from_array_and_json_serialization(): void
    {
        $supplier = Supplier::query()->create([
            'name' => 'Gamevion',
            'slug' => 'gamevion',
            'api_config' => ['bearer_token' => 'secret-value'],
            'currency' => 'MYR',
        ]);

        $this->assertArrayNotHasKey('api_config', $supplier->toArray());
        $this->assertStringNotContainsString('secret-value', $supplier->toJson());
    }

    public function test_is_active_defaults_to_true(): void
    {
        $supplier = Supplier::query()->create([
            'name' => 'Gamevion',
            'slug' => 'gamevion',
            'api_config' => [],
            'currency' => 'MYR',
        ]);

        // The DB column default isn't reflected on the in-memory
        // instance create() returns — only a real row read shows it.
        $reloaded = Supplier::query()->findOrFail($supplier->id);

        $this->assertTrue($reloaded->is_active);
    }

    /** ADR-083 2026-12-04 addendum, decision 3: 60 minutes unless set, never under 5. */
    public function test_balance_reading_interval_defaults_to_an_hour_and_has_a_floor(): void
    {
        $make = fn (array $config) => new Supplier(['api_config' => $config]);

        $this->assertSame(60, $make([])->balanceReadingMinutes());
        $this->assertSame(30, $make(['balance_reading_minutes' => '30'])->balanceReadingMinutes());
        $this->assertSame(5, $make(['balance_reading_minutes' => '1'])->balanceReadingMinutes());
        $this->assertSame(60, $make(['balance_reading_minutes' => 'abc'])->balanceReadingMinutes());
    }

    /** ADR-137 decision 17: Gamevion recognises a reference for 31 days, so its window is 30, not the default 90. */
    public function test_gamevion_s_same_reference_window_is_its_protocol_fact(): void
    {
        $gamevion = Supplier::query()->create(['name' => 'Gamevion', 'slug' => 'gamevion', 'currency' => 'MYR', 'api_config' => []]);
        $digiflazz = Supplier::query()->create(['name' => 'Digiflazz', 'slug' => 'digiflazz', 'currency' => 'IDR', 'api_config' => []]);

        $this->assertSame(30, $gamevion->pendingPolicy()['max_age_days']);
        $this->assertSame(90, $digiflazz->pendingPolicy()['max_age_days']);
    }
}
