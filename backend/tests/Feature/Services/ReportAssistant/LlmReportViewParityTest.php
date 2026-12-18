<?php

namespace Tests\Feature\Services\ReportAssistant;

use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\PaymentSettlement;
use App\Models\Reseller;
use App\Models\SettledTransaction;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Order\DeliveryStatus;
use App\Services\Region\Region;
use App\Services\Report\ReportScope;
use App\Services\Report\ReportService;
use App\Support\ContactMask;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * ADR-087 2026-10-08 addendum: the Report Assistant's view must give the
 * Reports page's numbers. The view inlines the Net Sales SQL (a frozen
 * migration), so this is the guard that fails if either side drifts.
 */
class LlmReportViewParityTest extends TestCase
{
    use RefreshDatabase;

    private function profit(Order $order, LedgerOwnerType $owner, int $amount): void
    {
        LedgerEntry::query()->create([
            'owner_type' => $owner->value, 'owner_id' => $owner === LedgerOwnerType::Platform ? null : $order->affiliate_id,
            'type' => 'order_profit', 'amount' => $amount, 'reference_type' => 'order', 'reference_id' => $order->id,
        ]);
    }

    public function test_view_totals_match_the_reports_summary(): void
    {
        $paid = ['paid_at' => '2026-09-15 10:00:00'];

        $delivered = Order::factory()->delivered()->create($paid);
        $this->profit($delivered, LedgerOwnerType::Platform, 100);

        // Affiliate order: platform and affiliate each earn a share.
        $affiliate = Order::factory()->delivered()->create($paid + ['final_amount' => 1300, 'pricing_basis' => 'affiliate']);
        $this->profit($affiliate, LedgerOwnerType::Platform, 80);
        $this->profit($affiliate, LedgerOwnerType::Affiliate, 120);

        // Voucher-discounted order: final_amount is already net of it.
        $voucher = Order::factory()->delivered()->create($paid + ['voucher_discount' => 400, 'final_amount' => 700]);
        $this->profit($voucher, LedgerOwnerType::Platform, 100);

        // Retail failure: paid, no profit, stays in sales (voucher, ADR-004).
        Order::factory()->create($paid + ['delivery_status' => DeliveryStatus::Failed]);

        // Wallet failure refunded: nets out of sales.
        $reseller = Reseller::query()->create(['business_name' => 'Naeem', 'is_active' => true]);
        $refunded = Order::factory()->create($paid + ['delivery_status' => DeliveryStatus::Failed, 'final_amount' => 34351, 'wallet_reseller_id' => $reseller->id, 'pricing_basis' => 'reseller-wallet']);
        LedgerEntry::query()->create([
            'owner_type' => LedgerOwnerType::ResellerWallet->value, 'owner_id' => $reseller->id, 'type' => 'wallet_refund',
            'amount' => 34351, 'reference_type' => 'order', 'reference_id' => $refunded->id,
        ]);

        // Excluded on both sides.
        Order::factory()->delivered()->create($paid + ['is_test' => true]);
        Order::factory()->pending()->create();

        $report = app(ReportService::class)->summary(null, null, ReportScope::all());
        $view = DB::table('llm_report_orders')
            ->selectRaw('COUNT(*) as orders_count, SUM(net_sales) as net_sales, SUM(wallet_refund) as wallet_refund, SUM(platform_profit) as platform_profit, SUM(affiliate_profit) as affiliate_profit')
            ->first();

        $this->assertSame($report['orders_count'], (int) $view->orders_count);
        $this->assertSame($report['total_sales'], (int) $view->net_sales);
        $this->assertSame($report['platform_profit'], (int) $view->platform_profit);
        $this->assertSame($report['affiliate_profit'], (int) $view->affiliate_profit);
        $this->assertSame(34351, (int) $view->wallet_refund);
        $this->assertSame(1100 + 1300 + 700 + 1100, $report['total_sales']); // sanity: the refunded order nets to 0
    }

    /** ADR-154 decision 28: the view's FX difference is the books' FX line, per region, through its frozen copy of the formula. */
    public function test_view_fx_difference_matches_the_books_per_region(): void
    {
        $this->travelTo('2026-12-20 04:00:00');
        $paid = ['paid_at' => '2026-12-15 10:00:00'];
        $settle = function (?Order $order, string $currency, int $amount, ?int $localGross) {
            static $n = 0;
            $settlement = PaymentSettlement::query()->create([
                'gateway' => 'hitpay', 'currency' => 'MYR', 'date_from' => '2026-12-18', 'date_to' => '2026-12-18',
                'matched_gross_sen' => 0, 'matched_fee_sen' => 0, 'matched_net_sen' => 0,
                'file_gross_sen' => $amount, 'file_fee_sen' => 0, 'file_net_sen' => $amount, 'adjustment_sen' => 0,
                'status' => 'matched', 'original_filename' => 'x',
            ]);
            SettledTransaction::query()->create([
                'gateway' => 'hitpay', 'transaction_id' => 'v'.(++$n), 'payment_ref' => 'v'.$n,
                'matched_type' => $order ? 'order' : null, 'matched_id' => $order?->id,
                'local_gross_sen' => $localGross, 'local_fee_sen' => 0, 'amount_sen' => $amount, 'fee_sen' => 0, 'net_amount_sen' => $amount,
                'charge_currency' => $currency, 'charge_amount_minor' => 336, 'acquirer' => 'x', 'settled_on' => '2026-12-18', 'payment_settlement_id' => $settlement->id,
            ]);
        };

        $my = Order::factory()->delivered()->create($paid + ['final_amount' => 1000]);
        $sg = Order::factory()->delivered()->create($paid + ['final_amount' => 1080, 'region' => 'SG', 'currency' => 'SGD', 'charge_amount_minor' => 336]);
        $ph = Order::factory()->delivered()->create($paid + ['final_amount' => 700, 'region' => 'PH', 'currency' => 'PHP', 'charge_amount_minor' => 10700]);
        $settle($my, 'MYR', 1000, 1000);
        $settle($sg, 'SGD', 1069, 1080);
        $settle($ph, 'PHP', 705, 700);
        $settle(null, 'PHP', 500, null);

        [$from, $to] = app(ReportService::class)->dateRangeFromDates('2026-12-01', '2026-12-31');
        foreach (Region::cases() as $region) {
            $view = (int) DB::table('llm_report_orders')->where('region', $region->value)->sum('fx_difference_sen');
            $this->assertSame(app(ReportService::class)->foreignExchange($from, $to, new ReportScope(region: $region))['settled_fx_sen'], $view, $region->value);
        }
        $row = DB::table('llm_report_orders')->where('order_id', $sg->id)->first();
        $this->assertSame(['SG', 'SGD', 336, 1069, -11], [$row->region, $row->currency, (int) $row->charged_minor, (int) $row->settled_sen, (int) $row->fx_difference_sen]);
    }

    /** ADR-155 decision 9: the views mask contact as ContactMask does, and key a buyer by their first order. */
    public function test_the_views_mask_customer_contact(): void
    {
        $first = Order::factory()->delivered()->create(['paid_at' => '2026-09-15 10:00:00', 'customer_email' => 'johnny@gmail.com', 'customer_phone' => '+60 12-345 6789', 'customer_phone_msisdn' => '60123456789']);
        $second = Order::factory()->delivered()->create(['paid_at' => '2026-09-15 10:00:00', 'customer_email' => 'johnny@gmail.com', 'customer_phone_msisdn' => null]);

        $rows = DB::table('llm_report_orders')->whereIn('order_id', [$first->id, $second->id])->orderBy('order_id')->get();

        $this->assertSame(ContactMask::email('johnny@gmail.com'), $rows[0]->customer_email_masked);
        $this->assertSame('••••789', $rows[0]->customer_phone_masked);
        $this->assertNull($rows[1]->customer_phone_masked);
        $this->assertSame([$first->id, $first->id], $rows->pluck('customer_key')->map(fn ($k) => (int) $k)->all());
        foreach (['customer_email', 'customer_phone'] as $raw) {
            $this->assertObjectNotHasProperty($raw, $rows[0]);
        }
        $this->assertNotContains('member_email', DB::getSchemaBuilder()->getColumnListing('llm_report_membership_fees'));
    }
}
