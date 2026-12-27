<?php

namespace Tests\Feature\Database;

use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ADR-116 2026-12-13 second addendum, decision 6: history is filled with the
 * Malaysia-only rule it was always read with, never re-read by libphonenumber.
 */
class CustomerPhoneMsisdnMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_existing_orders_keep_the_number_they_were_always_read_as(): void
    {
        // The masked report view (ADR-155) reads the column; put the earlier view back around the rerun.
        $views = require database_path('migrations/2026_12_25_100006_mask_contact_in_llm_report_views.php');
        $views->down();
        // SQLite does not drop a column an index still reads (ADR-136 2026-12-27 third addendum's index).
        $index = require database_path('migrations/2026_12_31_110000_index_orders_customer_phone_msisdn.php');
        $index->down();
        $migration = require database_path('migrations/2026_12_13_100000_add_customer_phone_msisdn.php');
        $migration->down();

        $phones = [
            '012-345 6789' => '60123456789',
            '1123456267' => '601123456267',
            '+65 8275 1992' => '6582751992',
            // An Indonesian mobile typed without +62 was read as +81 (Japan); it stays as it was.
            '81234567890' => '81234567890',
            '12' => null,
        ];
        $ids = [];
        foreach (array_keys($phones) as $raw) {
            $ids[$raw] = Order::factory()->create(['customer_phone' => $raw])->id;
        }

        $migration->up();
        $index->up();
        $views->up();

        foreach ($phones as $raw => $msisdn) {
            $this->assertSame($msisdn, Order::query()->findOrFail($ids[$raw])->customer_phone_msisdn, $raw);
        }
    }
}
