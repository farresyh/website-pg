<?php

namespace Tests\Feature\Database;

use App\Models\PaymentMethod;
use Database\Seeders\PaymentMethodSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** ADR-022 2026-12-03 addendum: `method_key` is the real method; renamed once, a second run changes nothing. */
class PaymentMethodKeyMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_gateway_suffixed_keys_become_the_real_method_and_state_is_kept(): void
    {
        $this->seed(PaymentMethodSeeder::class);
        DB::table('payment_methods')->update(['method_key' => DB::raw("CASE channel_code WHEN 'fpx' THEN 'fpx_chip' WHEN 'fpx_b2b1' THEN 'fpx_chip_b2b1' WHEN 'dnqr' THEN 'duitnow_qr_chip' END")]);
        PaymentMethod::query()->where('channel_code', 'fpx')->update(['is_active' => true]);

        $migration = require database_path('migrations/2026_12_03_200000_payment_method_key_is_the_real_method.php');
        $migration->up();
        $migration->up();

        $this->assertSame(
            ['dnqr' => 'duitnow_qr', 'fpx' => 'fpx', 'fpx_b2b1' => 'fpx_b2b1'],
            PaymentMethod::query()->orderBy('channel_code')->pluck('method_key', 'channel_code')->all(),
        );
        $this->assertTrue(PaymentMethod::query()->where('channel_code', 'fpx')->value('is_active'));
    }
}
