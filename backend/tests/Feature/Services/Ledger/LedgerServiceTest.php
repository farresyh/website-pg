<?php

namespace Tests\Feature\Services\Ledger;

use App\Models\LedgerEntry;
use App\Models\Order;
use App\Services\Ledger\InsufficientBalanceException;
use App\Services\Ledger\LedgerService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LedgerServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_account_starts_at_zero_balance(): void
    {
        $service = app(LedgerService::class);
        $service->openAccount('platform', null);

        $this->assertSame(0, $service->balance('platform', null));
    }

    /** ADR-152 decision 10: the order's recognition and its profit rows share one timestamp, so every reader files them in the same month. */
    public function test_order_profit_rows_are_dated_at_the_recognition_moment(): void
    {
        $this->travelTo('2026-11-30 15:59:59'); // 23:59:59 MYT on the last night of the month
        $order = Order::factory()->create(['recognised_at' => null]);
        // The clock moves between the order save and the ledger write, as it does on a real delivery.
        Order::saved(fn () => $this->travel(1)->seconds());

        app(LedgerService::class)->creditOrderProfit($order);

        $recognisedAt = $order->fresh()->recognised_at->toDateTimeString();
        $this->assertSame('2026-11-30 15:59:59', $recognisedAt);
        $this->assertSame(
            [$recognisedAt, $recognisedAt],
            LedgerEntry::query()->where('reference_id', $order->id)->pluck('created_at')->map->toDateTimeString()->all(),
        );
    }

    /** A partial delivery's settlement credits later than recognition; its rows are dated when written, never earlier. */
    public function test_order_profit_rows_of_an_already_recognised_order_are_dated_now(): void
    {
        $order = Order::factory()->create(['recognised_at' => '2026-11-10 00:00:00']);
        $this->travelTo('2026-12-02 03:00:00');

        app(LedgerService::class)->creditOrderProfit($order);

        $this->assertSame(
            ['2026-12-02 03:00:00', '2026-12-02 03:00:00'],
            LedgerEntry::query()->where('reference_id', $order->id)->pluck('created_at')->map->toDateTimeString()->all(),
        );
    }

    public function test_credit_increases_balance(): void
    {
        $service = app(LedgerService::class);
        $service->openAccount('platform', null);

        $service->credit('platform', null, 500, 'order_profit', 'order', 1);
        $service->credit('platform', null, 300, 'order_profit', 'order', 2);

        $this->assertSame(800, $service->balance('platform', null));
    }

    /** 2026-09-29 audit: DB-level backstop — Platform rows have a NULL owner_id, which must still collide. */
    public function test_a_second_order_profit_for_the_same_owner_and_order_is_rejected_by_the_database(): void
    {
        $service = app(LedgerService::class);
        $service->credit('platform', null, 500, 'order_profit', 'order', 1);
        $service->credit('affiliate', 7, 50, 'order_profit', 'order', 1); // different owner, same order: fine

        $this->expectException(UniqueConstraintViolationException::class);

        $service->credit('platform', null, 500, 'order_profit', 'order', 1);
    }

    /** Recurring fees legitimately repeat against the same subscription/membership every cycle. */
    public function test_a_reasoned_correction_may_share_the_reference_of_the_original_entry(): void
    {
        // Prod shape (order 15, ADR-105): an admin correction on an order that already has its profit entry.
        $service = app(LedgerService::class);
        $service->credit('platform', null, 37, 'order_profit', 'order', 15);
        $service->credit('platform', null, -10, 'order_profit', 'order', 15, 1, 'ADR-105 correction');

        $this->assertSame(27, $service->balance('platform', null));
    }

    public function test_recurring_fee_types_may_repeat_against_the_same_reference(): void
    {
        $service = app(LedgerService::class);
        $service->credit('platform', null, 1990, 'membership_fee', 'membership', 3);
        $service->credit('platform', null, 1990, 'membership_fee', 'membership', 3);
        $service->credit('affiliate', 2, -5000, 'affiliate_tier_fee', 'affiliate_subscription', 4);
        $service->credit('affiliate', 2, -5000, 'affiliate_tier_fee', 'affiliate_subscription', 4);

        $this->assertSame(3980, $service->balance('platform', null));
        $this->assertSame(-10000, $service->balance('affiliate', 2));
    }

    public function test_withdraw_decreases_balance_when_sufficient(): void
    {
        $service = app(LedgerService::class);
        $service->openAccount('affiliate', 1);
        $service->credit('affiliate', 1, 1000, 'order_profit', 'order', 1);

        $service->withdraw('affiliate', 1, 400, 'withdrawal', 55);

        $this->assertSame(600, $service->balance('affiliate', 1));
    }

    public function test_withdraw_rejects_when_insufficient_balance_and_leaves_balance_unchanged(): void
    {
        $service = app(LedgerService::class);
        $service->openAccount('affiliate', 2);
        $service->credit('affiliate', 2, 300, 'order_profit', 'order', 1);

        try {
            $service->withdraw('affiliate', 2, 400, 'withdrawal', 56);
            $this->fail('Expected InsufficientBalanceException was not thrown.');
        } catch (InsufficientBalanceException) {
            // expected
        }

        $this->assertSame(300, $service->balance('affiliate', 2));
    }
}
