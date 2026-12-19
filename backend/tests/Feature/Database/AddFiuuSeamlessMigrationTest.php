<?php

namespace Tests\Feature\Database;

use App\Models\PaymentMethod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Fiuu rows are inserted only where methods already exist (production),
 * so the migrated test database never runs that branch: this does. A run
 * stopped part-way can run again (local dev, 2026-12-19).
 */
class AddFiuuSeamlessMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_adds_the_two_fiuu_rows_off_once_and_can_run_again(): void
    {
        PaymentMethod::query()->create(['channel_code' => 'tng_b', 'method_key' => 'tng', 'label' => "Touch 'n Go eWallet", 'category' => 'ewallet', 'gateway' => 'curlec', 'is_active' => true, 'percentage_rate' => 1.5, 'flat_fee_minor' => 0]);
        $migration = require database_path('migrations/2026_12_26_100000_add_fiuu_seamless.php');

        $migration->up();
        $migration->up();

        $rows = PaymentMethod::query()->where('gateway', 'fiuu')->orderBy('channel_code')->get();
        $this->assertSame(['grab_f', 'tng_f'], $rows->pluck('channel_code')->all());
        $this->assertSame(['grabpay', 'tng'], $rows->pluck('method_key')->all());
        $this->assertFalse($rows->contains('is_active', true));
        $this->assertSame([200000, 200000], $rows->pluck('max_order_minor')->all());
        $this->assertFalse((bool) $rows->first()->offered_reseller_topup);
    }
}
