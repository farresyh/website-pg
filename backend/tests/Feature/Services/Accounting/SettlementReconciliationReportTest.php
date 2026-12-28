<?php

namespace Tests\Feature\Services\Accounting;

use App\Models\Order;
use App\Services\Accounting\SettlementFileParser;
use App\Services\Accounting\SettlementReconciliationReport;
use App\Services\Accounting\SettlementReconciliationService;
use App\Services\Order\PaymentStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\SettlementFixture;
use Tests\TestCase;

/** ADR-083 2026-11-25 addendum, decision 11: the month's CHIP money, from reconciled rows only. */
class SettlementReconciliationReportTest extends TestCase
{
    use RefreshDatabase;

    private function ingest(string $path): void
    {
        (new SettlementReconciliationService(new SettlementFileParser))->ingest(new UploadedFile($path, basename($path).'.xlsx', null, null, true), null);
        unlink($path);
    }

    public function test_it_lists_the_months_settled_transactions_and_one_payout_per_settlement(): void
    {
        Storage::fake(config('filesystems.accounting_disk'));
        Order::factory()->create(['payment_gateway' => 'chip', 'payment_ref' => 'tx-1', 'order_number' => 'PG-ONE', 'payment_status' => PaymentStatus::Paid, 'paid_at' => '2026-10-30 12:00:00', 'final_amount' => 1100]);

        $this->ingest(SettlementFixture::build('2026-10-30 to 2026-10-31', '22.00', '2.00', '20.00', [
            ['transaction_id' => 'tx-1', 'reference' => 'PG-ONE', 'amount' => '11.00', 'fee' => '1.00', 'net' => '10.00', 'settled_on' => '2026-10-31 10:00'],
            ['transaction_id' => 'tx-stray', 'reference' => 'PG-NONE', 'amount' => '11.00', 'fee' => '1.00', 'net' => '10.00', 'settled_on' => '2026-10-31 11:00'],
        ]));
        // The next export repeats the boundary line and adds November.
        $this->ingest(SettlementFixture::build('2026-10-31 to 2026-11-01', '22.00', '2.00', '20.00', [
            ['transaction_id' => 'tx-1', 'reference' => 'PG-ONE', 'amount' => '11.00', 'fee' => '1.00', 'net' => '10.00', 'settled_on' => '2026-10-31 10:00'],
            ['transaction_id' => 'tx-nov', 'reference' => 'PG-NOV', 'amount' => '11.00', 'fee' => '1.00', 'net' => '10.00', 'settled_on' => '2026-11-01 09:00'],
        ]));

        $report = app(SettlementReconciliationReport::class)->forMonth(2026, 10, 'chip');
        $report['transactions'] = $report['transactions']->all();

        $this->assertSame(['tx-1', 'tx-stray'], array_column($report['transactions'], 'transaction_id'));
        $this->assertSame(['order', 'unmatched'], array_column($report['transactions'], 'matched_type'));
        $this->assertSame('PG-ONE', $report['transactions'][0]['matched_reference']);
        // The repeated boundary line counts once: October has one payout of two transactions.
        $this->assertCount(1, $report['payouts']);
        $this->assertSame([2, 2200, 200, 2000], [$report['payouts'][0]['transactions'], $report['payouts'][0]['gross_sen'], $report['payouts'][0]['fee_sen'], $report['payouts'][0]['net_sen']]);
        $this->assertSame('2026-10-30 to 2026-10-31', $report['payouts'][0]['period']);
    }
}
