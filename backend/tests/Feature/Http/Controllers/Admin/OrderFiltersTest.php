<?php

namespace Tests\Feature\Http\Controllers\Admin;

use App\Models\Order;
use App\Models\PaymentSettlement;
use App\Models\SettledTransaction;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\PaymentStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AdminOrderControllerFixtures;
use Tests\TestCase;

/** ADR-092 2026-11-26 addendum (PRD §16 item 204). */
class OrderFiltersTest extends TestCase
{
    use AdminOrderControllerFixtures;
    use RefreshDatabase;

    /** @return list<string> */
    private function numbers(string $query): array
    {
        return collect($this->getJson('/api/orders'.$query)->assertOk()->json('data'))->pluck('order_number')->sort()->values()->all();
    }

    private function paid(string $number, DeliveryStatus $delivery): void
    {
        $this->order(['order_number' => $number, 'payment_status' => PaymentStatus::Paid->value, 'delivery_status' => $delivery->value]);
    }

    public function test_processing_is_processing_and_pending(): void
    {
        $this->paid('KRS-PROCESSING', DeliveryStatus::Processing);
        $this->paid('KRS-PENDING', DeliveryStatus::Pending);
        $this->paid('KRS-REVIEW', DeliveryStatus::NeedsReview);
        $this->paid('KRS-DONE', DeliveryStatus::Delivered);
        $this->actingAsAdmin();

        $this->assertSame(['KRS-PENDING', 'KRS-PROCESSING'], $this->numbers('?status=processing'));
    }

    public function test_payment_filter_narrows_by_payment_status_only_when_sent(): void
    {
        $this->paid('KRS-PAID', DeliveryStatus::Delivered);
        $this->order(['order_number' => 'KRS-WAITING']);
        $this->order(['order_number' => 'KRS-FAILED-PAY', 'payment_status' => PaymentStatus::Failed->value]);
        $this->actingAsAdmin();

        $this->assertSame(['KRS-PAID'], $this->numbers('?payment=paid'));
        $this->assertSame(['KRS-WAITING'], $this->numbers('?payment=pending'));
        $this->assertSame(['KRS-FAILED-PAY'], $this->numbers('?payment=failed'));
        $this->assertSame(['KRS-FAILED-PAY', 'KRS-PAID', 'KRS-WAITING'], $this->numbers(''));
        $this->assertSame(['KRS-FAILED-PAY', 'KRS-PAID', 'KRS-WAITING'], $this->numbers('?payment=bogus'));
    }

    public function test_removed_tabs_no_longer_filter(): void
    {
        $this->paid('KRS-PENDING', DeliveryStatus::Pending);
        $this->paid('KRS-DONE', DeliveryStatus::Delivered);
        $this->actingAsAdmin();

        $this->assertSame(['KRS-DONE', 'KRS-PENDING'], $this->numbers('?status=pending_delivery'));
        $this->assertSame(['KRS-DONE', 'KRS-PENDING'], $this->numbers('?status=awaiting_payment'));
    }

    public function test_summary_counts_paid_orders_only(): void
    {
        $this->paid('KRS-PAID', DeliveryStatus::Delivered);
        $this->order(['order_number' => 'KRS-WAITING']);
        $this->order(['order_number' => 'KRS-FAILED-PAY', 'payment_status' => PaymentStatus::Failed->value]);
        $this->actingAsAdmin();

        $this->getJson('/api/orders/summary')->assertOk()->assertJson(['today' => 1, 'all' => 1, 'completed' => 1]);
    }

    /** A card's number is the list its click opens (card → status + payment=paid). */
    public function test_every_card_equals_the_list_it_opens(): void
    {
        foreach (DeliveryStatus::cases() as $delivery) {
            foreach (PaymentStatus::cases() as $payment) {
                $this->order(['payment_status' => $payment->value, 'delivery_status' => $delivery->value]);
            }
        }
        $this->order(['payment_status' => PaymentStatus::Paid->value])->forceFill(['created_at' => now()->subDays(2)])->save();
        $this->actingAsAdmin();

        $summary = $this->getJson('/api/orders/summary')->assertOk()->json();
        $this->assertNotEmpty($summary);

        foreach ($summary as $card => $count) {
            $status = $card === 'all' ? '' : "&status={$card}";
            $total = $this->getJson("/api/orders?payment=paid{$status}")->assertOk()->json('total');
            $this->assertSame($total, $count, "card {$card}");
        }
    }

    public function test_export_scope_names_the_payment_filter(): void
    {
        $this->paid('KRS-PAID-EXPORT', DeliveryStatus::Delivered);
        $this->order(['order_number' => 'KRS-UNPAID-EXPORT', 'payment_status' => PaymentStatus::Failed->value]);
        $this->actingAsAdmin();

        $response = $this->get('/api/orders/export?payment=paid')->assertOk();

        $path = tempnam(sys_get_temp_dir(), 'export-test-');
        file_put_contents($path, file_get_contents($response->getFile()->getPathname()));
        $zip = new \ZipArchive;
        $zip->open($path);
        $orders = (string) $zip->getFromName('xl/worksheets/sheet2.xml');
        $summary = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        unlink($path);

        $this->assertStringContainsString('KRS-PAID-EXPORT', $orders);
        $this->assertStringNotContainsString('KRS-UNPAID-EXPORT', $orders);
        $this->assertStringContainsString('payment: paid', $summary);
    }

    /** ADR-154 decision 28: an SGD order of S$3.36 booked at RM11.00, settled at RM10.69. */
    private function settledSingaporeOrder(): Order
    {
        $order = $this->order([
            'order_number' => 'PG-SG', 'payment_status' => PaymentStatus::Paid->value, 'delivery_status' => DeliveryStatus::Delivered->value,
            'region' => 'SG', 'currency' => 'SGD', 'charge_selling_minor' => 306, 'charge_promo_minor' => 0, 'charge_voucher_minor' => 0,
            'charge_fee_minor' => 30, 'charge_amount_minor' => 336,
        ]);
        $settlement = PaymentSettlement::query()->create([
            'gateway' => 'hitpay', 'currency' => 'MYR', 'date_from' => '2026-12-18', 'date_to' => '2026-12-18',
            'matched_gross_sen' => 0, 'matched_fee_sen' => 0, 'matched_net_sen' => 0,
            'file_gross_sen' => 1069, 'file_fee_sen' => 0, 'file_net_sen' => 1069, 'adjustment_sen' => 0,
            'status' => 'matched', 'original_filename' => 'x',
        ]);
        SettledTransaction::query()->create([
            'gateway' => 'hitpay', 'transaction_id' => 't-sg', 'payment_ref' => 'r-sg', 'matched_type' => 'order', 'matched_id' => $order->id,
            'local_gross_sen' => 1100, 'local_fee_sen' => 100, 'amount_sen' => 1069, 'fee_sen' => 10, 'net_amount_sen' => 1059,
            'charge_currency' => 'SGD', 'charge_amount_minor' => 336, 'acquirer' => 'x', 'settled_on' => '2026-12-18', 'payment_settlement_id' => $settlement->id,
        ]);

        return $order;
    }

    public function test_region_filter_narrows_the_list_and_refuses_an_unknown_region(): void
    {
        $this->paid('PG-MY', DeliveryStatus::Delivered);
        $this->settledSingaporeOrder();
        $this->actingAsAdmin();

        $this->assertSame(['PG-SG'], $this->numbers('?region=SG'));
        $this->assertSame(['PG-MY'], $this->numbers('?region=MY'));
        $this->assertSame(['PG-MY', 'PG-SG'], $this->numbers(''));
        $this->getJson('/api/orders?region=ID')->assertStatus(422)->assertJsonValidationErrors('region');
    }

    public function test_a_foreign_order_detail_shows_its_charge_and_its_settled_fx_difference(): void
    {
        $sg = $this->settledSingaporeOrder();
        $this->paid('PG-MY', DeliveryStatus::Delivered);
        $this->actingAsAdmin();

        $this->getJson("/api/orders/{$sg->id}")->assertOk()
            ->assertJsonPath('charge.final', 'S$3.36')
            ->assertJsonPath('charge.fee', 'S$0.30')
            ->assertJsonPath('settlement.settled_sen', 1069)
            ->assertJsonPath('settlement.fx_sen', -31);
        $my = Order::query()->where('order_number', 'PG-MY')->sole();
        $this->getJson("/api/orders/{$my->id}")->assertOk()->assertJsonPath('charge', null)->assertJsonPath('settlement', null);
    }

    public function test_export_carries_the_region_the_charge_and_the_fx_difference(): void
    {
        $this->paid('PG-MY', DeliveryStatus::Delivered);
        $this->settledSingaporeOrder();
        $this->actingAsAdmin();

        $response = $this->get('/api/orders/export?region=SG')->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'export-test-');
        file_put_contents($path, file_get_contents($response->getFile()->getPathname()));
        $zip = new \ZipArchive;
        $zip->open($path);
        $orders = (string) $zip->getFromName('xl/worksheets/sheet2.xml');
        $summary = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        unlink($path);

        $this->assertStringContainsString('PG-SG', $orders);
        $this->assertStringNotContainsString('PG-MY', $orders);
        $this->assertStringContainsString('S$3.36', $orders);
        $this->assertStringContainsString('<v>-0.31</v>', $orders);
        $this->assertStringContainsString('Singapore', $summary);
    }
}
