<?php

namespace Tests\Feature\Services\Accounting;

use App\Models\PaymentSettlement;
use App\Models\SettledTransaction;
use App\Services\Accounting\MonthlyAccountingSummaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * ADR-154 decision 15: the settlement gain splits into payment processing
 * and FX in one query, so the two always add up to the one figure the books
 * had before the split, per gateway and in total.
 */
class ForeignExchangeLineTest extends TestCase
{
    use RefreshDatabase;

    private function row(string $gateway, int $amount, int $fee, ?int $localGross, ?int $localFee, string $currency = 'MYR', string $settledOn = '2026-12-10'): void
    {
        static $n = 0;
        $settlement = PaymentSettlement::query()->create([
            'gateway' => $gateway, 'currency' => 'MYR', 'date_from' => $settledOn, 'date_to' => $settledOn,
            'matched_gross_sen' => 0, 'matched_fee_sen' => 0, 'matched_net_sen' => 0,
            'file_gross_sen' => $amount, 'file_fee_sen' => $fee, 'file_net_sen' => $amount - $fee, 'adjustment_sen' => 0,
            'status' => 'matched', 'original_filename' => 'x',
        ]);
        SettledTransaction::query()->create([
            'gateway' => $gateway, 'transaction_id' => 't'.(++$n), 'payment_ref' => 'r'.$n,
            'matched_type' => $localGross === null ? null : 'order', 'matched_id' => $localGross === null ? null : $n,
            'local_gross_sen' => $localGross, 'local_fee_sen' => $localFee,
            'amount_sen' => $amount, 'fee_sen' => $fee, 'net_amount_sen' => $amount - $fee,
            'charge_currency' => $currency, 'charge_amount_minor' => $currency === 'MYR' ? $amount : 336,
            'acquirer' => 'x', 'settled_on' => $settledOn, 'payment_settlement_id' => $settlement->id,
        ]);
    }

    public function test_processing_and_fx_add_up_to_the_one_figure_before_the_split(): void
    {
        $this->row('chip', 1000, 19, 1000, 21);                 // MYR, matched: fee gain 2
        $this->row('hitpay', 1069, 10, 1080, 64, 'SGD');         // foreign, matched: FX −11, fee gain 54
        $this->row('hitpay', 1120, 10, 1080, 64, 'SGD');         // foreign, matched: FX +40, fee gain 54
        $this->row('hitpay', 700, 7, null, null, 'PHP');         // foreign, unmatched: its whole net, processing
        $this->row('hitpay', 500, 5, 500, 8);                    // MYR on HitPay: fee gain 3
        $this->row('hitpay', 999, 9, 1000, 20, 'SGD', '2026-11-30'); // another month: not counted

        [$from, $to] = MonthlyAccountingSummaryService::monthBounds(2026, 12);
        $lines = app(MonthlyAccountingSummaryService::class)->profitLines($from, $to);

        $before = (int) DB::table('chip_settled_transactions')->where('settled_on', '>=', '2026-12-01')->where('settled_on', '<', '2027-01-01')
            ->sum(DB::raw('amount_sen - fee_sen - COALESCE(local_gross_sen, 0) + COALESCE(local_fee_sen, 0)'));
        $this->assertSame($before, $lines['payment_processing_gain_loss_sen'] + $lines['foreign_exchange_gain_loss_sen']);
        $this->assertSame(29, $lines['foreign_exchange_gain_loss_sen']);
        $this->assertSame(54 + 54 + 693 + 3, $lines['payment_processing_gain_loss_hitpay_sen']);
        $this->assertSame(2, $lines['payment_processing_gain_loss_chip_sen']);
        $this->assertSame($lines['payment_processing_gain_loss_sen'], array_sum(array_map(fn (string $k) => $lines[$k], preg_grep('/^payment_processing_gain_loss_\w+_sen$/', array_keys($lines)))));
    }
}
