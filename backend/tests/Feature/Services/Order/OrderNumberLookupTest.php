<?php

namespace Tests\Feature\Services\Order;

use App\Models\Order;
use App\Services\Order\OrderNumberService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** ADR-136 2026-12-31 addendum, 1: an order number a person typed, read as the order it is. */
class OrderNumberLookupTest extends TestCase
{
    use RefreshDatabase;

    private function named(string $text): array
    {
        return app(OrderNumberService::class)->named($text);
    }

    public function test_it_finds_every_number_once_whatever_its_case(): void
    {
        $this->assertSame(['PG-ABCDEF123456', 'PG-ZZZZZZ999999'], $this->named('pg-abcdef123456 and PG-ABCDEF123456, also PG-ZZZZZZ999999'));
        $this->assertSame([], $this->named('no order here'));
    }

    public function test_characters_that_look_alike_are_read_as_the_order_they_match(): void
    {
        Order::factory()->create(['order_number' => 'PG-7OG1PODWOOP3']);
        Order::factory()->create(['order_number' => 'PG-ABCI2345L0O6']);

        $this->assertSame(['PG-7OG1PODWOOP3'], $this->named('order PG-70G1P0DW00P3 tak masuk'));
        $this->assertSame(['PG-7OG1PODWOOP3'], $this->named('PG-70G1P0DW00P3 / PG-7OG1PODWOOP3'), 'the same order twice is one');
        $this->assertSame(['PG-ABCI2345L0O6'], $this->named('pg-abcl23451oo6'));
    }

    public function test_an_exact_match_wins_and_two_possible_orders_are_never_guessed_between(): void
    {
        Order::factory()->create(['order_number' => 'PG-AAAAAAAAAAA0']);
        Order::factory()->create(['order_number' => 'PG-AAAAAAAAAAAO']);
        Order::factory()->create(['order_number' => 'PG-BBBBBBBBBB1I']);
        Order::factory()->create(['order_number' => 'PG-BBBBBBBBBBI1']);

        $this->assertSame(['PG-AAAAAAAAAAAO'], $this->named('PG-AAAAAAAAAAAO'));
        $this->assertSame(['PG-BBBBBBBBBB11'], $this->named('PG-BBBBBBBBBB11'));
    }

    public function test_a_number_made_only_of_such_characters_is_looked_up_as_typed(): void
    {
        Order::factory()->create(['order_number' => 'PG-OOOOOOOOOOOO']);

        $this->assertSame(['PG-000000000000'], $this->named('PG-000000000000'));
    }
}
