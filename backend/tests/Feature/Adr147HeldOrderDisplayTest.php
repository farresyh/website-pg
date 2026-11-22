<?php

namespace Tests\Feature;

use App\Http\Controllers\TrackOrderController;
use App\Models\Game;
use App\Models\Order;
use App\Models\Package;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\PaymentStatus;
use App\Services\Reseller\Bot\ResellerBotReplyFormatter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ADR-147 decisions 8 and 14: a held order says when it will be sent, as a
 * UTC instant on the wire and in Malaysia time in the bot's text; a package
 * inside its supplier's cutoff lists when that ends.
 */
class Adr147HeldOrderDisplayTest extends TestCase
{
    use RefreshDatabase;

    private function order(array $overrides = []): Order
    {
        $game = Game::query()->create(['name' => 'Mobile Legends', 'slug' => 'mobile-legends']);
        $package = Package::query()->create(['game_id' => $game->id, 'name' => '86 Diamonds', 'cost_price' => 1000, 'standard_selling_price' => 1150, 'is_active' => true]);

        return Order::query()->create(array_merge([
            'placed_via' => 'storefront', 'affiliate_id' => $this->primaryAffiliate()->id, 'order_number' => 'PG-HELD1',
            'customer_email' => 'buyer@example.com', 'player_id' => '123456', 'game_id' => $game->id, 'package_id' => $package->id,
            'cost_price' => 1000, 'standard_selling_price' => 1150, 'selling_price' => 1150, 'transaction_fee' => 0, 'final_amount' => 1150,
            'platform_profit' => 150, 'affiliate_profit' => 0,
            'payment_status' => PaymentStatus::Paid->value, 'delivery_status' => DeliveryStatus::NotStarted->value,
            'fulfil_not_before' => '2026-11-22 17:30:00',
        ], $overrides));
    }

    public function test_a_held_order_carries_held_until_until_it_starts(): void
    {
        $this->travelTo('2026-11-22 16:30:00');
        $order = $this->order();

        $this->assertSame('2026-11-22T17:30:00.000000Z', TrackOrderController::customerSafePayload($order)['held_until']);
        $this->assertStringContainsString('Ditahan hingga 01:30 (cut off pembekal)', ResellerBotReplyFormatter::trackOrder($order));

        // Released (or started): the column stays as the record, the field clears.
        $this->travelTo('2026-11-22 17:30:01');
        $this->assertNull($order->fresh()->heldUntil());
        $order->update(['delivery_status' => DeliveryStatus::Processing->value]);
        $this->travelTo('2026-11-22 16:30:00');
        $this->assertNull($order->fresh()->heldUntil());
        $this->assertStringContainsString('Diproses', ResellerBotReplyFormatter::trackOrder($order->fresh()));
    }

    public function test_the_bot_list_notes_a_package_inside_its_supplier_cutoff(): void
    {
        $game = Game::query()->create(['name' => 'Mobile Legends', 'slug' => 'mobile-legends', 'reseller_code' => 'MLMY']);
        $package = new Package(['name' => '86 Diamonds']);
        $items = collect([
            ['code' => 'MLMY-86', 'package' => $package, 'available_at' => '2026-11-22T17:30:00Z'],
            ['code' => 'MLMY-172', 'package' => new Package(['name' => '172 Diamonds']), 'available_at' => null],
        ]);

        $text = implode("\n", ResellerBotReplyFormatter::listPackages($game, $items, fn () => 1000));

        $this->assertStringContainsString("Kod   : MLMY-86\nNota  : Cut off pembekal hingga 01:30", $text);
        $this->assertStringNotContainsString("MLMY-172\nNota", $text);
    }
}
