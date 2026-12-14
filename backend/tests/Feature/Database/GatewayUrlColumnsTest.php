<?php

namespace Tests\Feature\Database;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A gateway URL has no length limit (Touch 'n Go's cashier link via Curlec
 * is 555 characters), so every column that stores one is `text`. sqlite never
 * enforces a varchar length, so a test that only saves a long URL would pass
 * against a 255 column; the type is what MySQL enforces.
 */
class GatewayUrlColumnsTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string, string}> */
    public static function gatewayUrlColumns(): array
    {
        return [
            'membership checkout' => ['membership_checkout_attempts', 'checkout_url'],
            'wallet top-up' => ['wallet_topup_attempts', 'checkout_url'],
            'payment hand-off' => ['payment_handoffs', 'target'],
        ];
    }

    #[DataProvider('gatewayUrlColumns')]
    public function test_a_column_holding_a_gateway_url_has_no_length_limit(string $table, string $column): void
    {
        $this->assertSame('text', Schema::getColumnType($table, $column));
    }
}
