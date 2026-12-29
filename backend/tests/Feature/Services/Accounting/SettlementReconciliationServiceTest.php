<?php

namespace Tests\Feature\Services\Accounting;

use App\Models\AccountingPeriodClose;
use App\Models\AdminUser;
use App\Models\MembershipCheckoutAttempt;
use App\Models\MembershipPlan;
use App\Models\Order;
use App\Models\PaymentSettlement;
use App\Models\Reseller;
use App\Models\SettledTransaction;
use App\Models\WalletTopupAttempt;
use App\Services\Accounting\MonthlyAccountingSummaryService;
use App\Services\Accounting\ParsedSettlementFile;
use App\Services\Accounting\ParsedSettlementTransaction;
use App\Services\Accounting\SettlementFileParser;
use App\Services\Accounting\SettlementIngestResult;
use App\Services\Accounting\SettlementMatchType;
use App\Services\Accounting\SettlementReconciliationService;
use App\Services\Membership\MembershipCheckoutAttemptStatus;
use App\Services\Order\PaymentStatus;
use App\Services\Payment\Charge;
use App\Services\Reseller\WalletTopupAttemptStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\Support\SettlementFixture;
use Tests\TestCase;

/**
 * ADR-110 PR-B (fills ADR-083 decision 7) + its same-day addendum (the
 * `chip_settled_transactions` dedup guard against a re-uploaded or
 * date-overlapping settlement file).
 */
class SettlementReconciliationServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.accounting_disk'));
    }

    private function service(): SettlementReconciliationService
    {
        return new SettlementReconciliationService(new SettlementFileParser);
    }

    private function ingest(string $path, string $name = 'settlement.xlsx'): SettlementIngestResult
    {
        return $this->service()->ingest(new UploadedFile($path, $name, null, null, true), null);
    }

    private function refusal(callable $upload): string
    {
        try {
            $upload();
        } catch (ValidationException $e) {
            return $e->errors()['file'][0];
        }

        $this->fail('expected the upload to be refused');
    }

    private function paidMembershipAttempt(array $overrides = []): MembershipCheckoutAttempt
    {
        $plan = MembershipPlan::query()->where('name', 'Tier 2')->firstOrFail();

        return MembershipCheckoutAttempt::query()->create(array_merge([
            'affiliate_id' => $this->primaryAffiliate()->id,
            'email' => 'sub@example.com',
            'membership_plan_id' => $plan->id,
            'fee_sen' => $plan->fee_sen,
            'total_charged_sen' => $plan->fee_sen + 100,
            'channel_code' => 'fpx',
            'gateway' => 'chip',
            'subscription_number' => 'MS-'.uniqid(),
            'idempotency_key' => 'idem-'.uniqid(),
            'status' => MembershipCheckoutAttemptStatus::Paid->value,
        ], $overrides));
    }

    private function paidWalletTopupAttempt(array $overrides = []): WalletTopupAttempt
    {
        $reseller = Reseller::query()->create(['business_name' => 'Wallet Reseller', 'is_active' => true]);

        return WalletTopupAttempt::query()->create(array_merge([
            'reseller_id' => $reseller->id,
            'reference' => 'WT-'.uniqid(),
            'amount_sen' => 9000,
            'total_charged_sen' => 10000,
            'channel_code' => 'fpx',
            'gateway' => 'chip',
            'status' => WalletTopupAttemptStatus::Paid->value,
            'expires_at' => now()->addMinutes(30),
        ], $overrides));
    }

    public function test_matches_a_transaction_to_a_paid_order_by_payment_ref(): void
    {
        $order = Order::factory()->create([
            'order_number' => 'PG-ABC123',
            'payment_gateway' => 'chip',
            'payment_ref' => 'tx-order-1',
            'payment_status' => PaymentStatus::Paid,
            'paid_at' => '2026-09-07 12:00:00',
            'final_amount' => 1100,
            'transaction_fee' => 100,
        ]);

        $path = SettlementFixture::build('2026-09-07 to 2026-09-07', '11.00', '1.00', '10.00', [
            ['transaction_id' => 'tx-order-1', 'reference' => 'PG-ABC123', 'amount' => '11.00', 'fee' => '1.00', 'net' => '10.00', 'settled_on' => '2026-09-07 12:32'],
        ]);

        $result = $this->ingest($path, 'settlement.xlsx');

        $this->assertSame(1, $result->newlyMatchedCount);
        $this->assertSame(0, $result->newlyUnmatchedCount);
        $this->assertSame(0, $result->alreadyReconciledSkippedCount);

        $recorded = SettledTransaction::query()->where('transaction_id', 'tx-order-1')->first();
        $this->assertSame(SettlementMatchType::Order, $recorded->matched_type);
        $this->assertSame($order->id, $recorded->matched_id);
        $this->assertSame($order->id, $recorded->matchedRecord()->id);

        unlink($path);
    }

    /** One HitPay-shaped payout: the charge id is the row's id, the payment-request id is the match key. */
    private function hitPayPayout(int $grossSen, int $feeSen, int $netSen): ParsedSettlementFile
    {
        return new ParsedSettlementFile(
            dateFrom: Carbon::parse('2026-09-07'),
            dateTo: Carbon::parse('2026-09-09'),
            fileGrossSen: $grossSen,
            fileFeeSen: $feeSen,
            fileNetSen: $netSen,
            transactions: [new ParsedSettlementTransaction(
                transactionId: 'charge-1',
                paymentRef: 'request-1',
                referenceCode: 'PG-HP1',
                amountSen: 1100,
                feeSen: 21,
                netAmountSen: 1079,
                acquirer: 'touch_n_go',
                settledOn: Carbon::parse('2026-09-09'),
                charged: Charge::myr(1100),
            )],
        );
    }

    private function hitPayOrder(): Order
    {
        return Order::factory()->create([
            'order_number' => 'PG-HP1',
            'payment_gateway' => 'hitpay',
            'payment_ref' => 'request-1',
            'payment_status' => PaymentStatus::Paid,
            'paid_at' => '2026-09-07 12:00:00',
            'final_amount' => 1100,
            'transaction_fee' => 21,
        ]);
    }

    /** ADR-083 2026-12-29 addendum, decision 14: one file of a busy month, more transactions than a statement takes values. */
    public function test_a_file_larger_than_one_batch_loses_and_repeats_nothing(): void
    {
        $order = $this->hitPayOrder();
        $topup = $this->paidWalletTopupAttempt(['gateway' => 'hitpay', 'chip_payment_ref' => 'request-2500', 'total_charged_sen' => 700, 'amount_sen' => 650]);
        $row = fn (int $i, string $id, string $ref, int $sen = 100) => new ParsedSettlementTransaction(transactionId: $id, paymentRef: $ref, referenceCode: null, amountSen: $sen, feeSen: 1, netAmountSen: $sen - 1, acquirer: 'x', settledOn: Carbon::parse('2026-09-09'), charged: Charge::myr($sen));
        $rows = array_map(fn (int $i) => match ($i) {
            1 => $row(1, 'charge-1', 'request-1', 1_100),
            2_500 => $row(2_500, 'charge-2500', 'request-2500', 700),
            default => $row($i, "charge-{$i}", "nobody-{$i}"),
        }, range(1, 2_600));
        // The gateway lists one transaction twice: the unique id keeps one of them and the rest of its batch.
        $rows[] = $row(0, 'charge-2590', 'nobody-2590');
        $file = fn (array $rows) => new ParsedSettlementFile(dateFrom: Carbon::parse('2026-09-07'), dateTo: Carbon::parse('2026-09-09'), fileGrossSen: array_sum(array_column($rows, 'amountSen')), fileFeeSen: count($rows), fileNetSen: array_sum(array_column($rows, 'netAmountSen')), transactions: $rows);

        $this->service()->record('hitpay', $file(array_slice($rows, 10, 5)), ['original_filename' => 'early.json'], null);
        DB::enableQueryLog();
        $outcome = $this->service()->record('hitpay', $file($rows), ['original_filename' => 'month.json'], null);

        $this->assertSame([2, 2_593, 6], [$outcome['newly_matched'], $outcome['newly_unmatched'], $outcome['already_reconciled_skipped']]);
        $this->assertSame(2_600, SettledTransaction::query()->count());
        $this->assertSame([1_100 + 700, 21 + 50], [$outcome['settlement']->matched_gross_sen, $outcome['settlement']->matched_fee_sen]);
        $this->assertSame([$order->id, $topup->id], SettledTransaction::query()->whereNotNull('matched_id')->orderBy('id')->pluck('matched_id')->all());
        $this->assertNotNull(SettledTransaction::query()->where('transaction_id', 'charge-2')->sole()->created_at);
        // Only the last batch, with the repeat in it, is written row by row.
        $this->assertLessThan(2_600, count(DB::getQueryLog()));

        $this->expectException(ValidationException::class);
        $this->service()->record('hitpay', $file($rows), ['original_filename' => 'again.json'], null);
    }

    public function test_the_waiting_list_comes_a_page_at_a_time_with_the_whole_count(): void
    {
        foreach (range(1, SettlementReconciliationService::LISTED + 3) as $i) {
            Order::factory()->create(['order_number' => sprintf('PG-W%04d', $i), 'payment_gateway' => 'chip', 'payment_ref' => "w-{$i}", 'payment_status' => PaymentStatus::Paid, 'paid_at' => '2026-09-07 12:00:00', 'final_amount' => 500]);
        }
        $page = fn (int $n) => $this->service()->paidButNotSettled(Carbon::parse('2026-09-07'), Carbon::parse('2026-09-07'), 'chip', $n);

        [$first, $second] = [$page(1), $page(2)];

        $this->assertSame([SettlementReconciliationService::LISTED + 3, 2], [$first['total'], $first['last_page']]);
        $this->assertSame(array_map(fn (int $i) => sprintf('PG-W%04d', $i), range(1, SettlementReconciliationService::LISTED + 3)), array_column([...$first['rows'], ...$second['rows']], 'reference'));
    }

    /** ADR-022 2026-12-05 review, correction 1: another gateway's row matches on its payment ref, not its own transaction id. */
    public function test_the_core_matches_another_gateways_row_on_its_payment_ref(): void
    {
        $order = $this->hitPayOrder();

        $outcome = $this->service()->record('hitpay', $this->hitPayPayout(1100, 21, 1079), ['original_filename' => 'payout-1.json'], null);

        $this->assertSame(1, $outcome['newly_matched']);
        $row = SettledTransaction::query()->firstOrFail();
        $this->assertSame(['hitpay', 'charge-1', 'request-1', $order->id], [$row->gateway, $row->transaction_id, $row->payment_ref, $row->matched_id]);
        $this->assertSame(['hitpay', 'matched'], [$outcome['settlement']->gateway, $outcome['settlement']->fresh()->status]);
        $this->assertSame([], $this->service()->paidButNotSettled(Carbon::parse('2026-09-07'), Carbon::parse('2026-09-07'), 'hitpay')['rows']);
    }

    /** ADR-022 2026-12-05 review: a net short of gross less fee (a payout fee, say) is variance, never booked silently. */
    public function test_a_settlement_whose_net_is_not_gross_less_fee_is_variance(): void
    {
        $this->hitPayOrder();

        $outcome = $this->service()->record('hitpay', $this->hitPayPayout(1100, 21, 1000), ['original_filename' => 'payout-1.json'], null);

        $this->assertSame(1, $outcome['newly_matched']);
        $this->assertSame('variance', $outcome['settlement']->fresh()->status);
    }

    private function settlementOf(string $day, string ...$charges): ParsedSettlementFile
    {
        $rows = array_map(fn (string $id) => new ParsedSettlementTransaction(transactionId: $id, paymentRef: 'request-1', referenceCode: 'PG-HP1', amountSen: 1100, feeSen: 21, netAmountSen: 1079, acquirer: 'x', settledOn: Carbon::parse($day), charged: Charge::myr(1100)), array_values($charges));
        $n = count($rows);

        return new ParsedSettlementFile(dateFrom: Carbon::parse($day), dateTo: Carbon::parse($day), fileGrossSen: 1100 * $n, fileFeeSen: 21 * $n, fileNetSen: 1079 * $n, transactions: $rows);
    }

    /** ADR-022 2026-12-29 addendum, decision 2: the money adds up, yet one payment arrived twice. */
    public function test_a_payment_settled_twice_in_one_file_is_variance_and_named(): void
    {
        $this->hitPayOrder();

        $settlement = $this->service()->record('hitpay', $this->settlementOf('2026-09-09', 'charge-1', 'charge-2'), ['original_filename' => 'a.json'], null)['settlement']->fresh();

        $this->assertSame('variance', $settlement->status);
        $this->assertCount(2, $settlement->transactions()->settledTwice()->get());
    }

    public function test_a_payment_settled_again_in_a_later_file_is_variance_and_leaves_the_first_as_it_was(): void
    {
        $this->hitPayOrder();
        $record = fn (string $day, string $charge) => $this->service()->record('hitpay', $this->settlementOf($day, $charge), ['original_filename' => "{$charge}.json"], null)['settlement'];

        $first = $record('2026-09-09', 'charge-1');
        $this->assertSame('matched', $first->fresh()->status);
        $second = $record('2026-10-10', 'charge-2');

        $this->assertSame(['matched', 'variance'], [$first->fresh()->status, $second->fresh()->status]);
        Sanctum::actingAs(AdminUser::factory()->create(['role' => 'super_admin']));
        $this->getJson("/api/accounting/settlements/{$second->id}")->assertOk()->assertJsonPath('settled_twice', $second->transactions()->pluck('id')->all());
    }

    /** Rows that match nothing share an empty match; they are unmatched, never "settled twice". */
    public function test_unmatched_rows_are_not_called_settled_twice(): void
    {
        $settlement = $this->service()->record('hitpay', $this->settlementOf('2026-09-09', 'charge-1', 'charge-2'), ['original_filename' => 'a.json'], null)['settlement'];

        $this->assertSame(0, $settlement->transactions()->settledTwice()->count());
    }

    /** The core's duplicate check is per gateway: the same payout recorded twice is refused and adds nothing. */
    public function test_the_core_refuses_a_payout_it_already_holds(): void
    {
        $this->hitPayOrder();
        $this->service()->record('hitpay', $this->hitPayPayout(1100, 21, 1079), ['original_filename' => 'payout-1.json'], null);

        $message = $this->refusal(fn () => $this->service()->record('hitpay', $this->hitPayPayout(1100, 21, 1079), ['original_filename' => 'payout-1.json'], null));

        $this->assertStringContainsString('already reconciled', $message);
        $this->assertSame(1, PaymentSettlement::query()->count());
    }

    /** ADR-022 2026-12-04 addendum, decision 24: a CHIP row is stamped CHIP and never matches another gateway's record. */
    public function test_a_chip_file_row_never_matches_another_gateways_order(): void
    {
        Order::factory()->create([
            'order_number' => 'PG-HITPAY1',
            'payment_gateway' => 'hitpay',
            'payment_ref' => 'tx-shared-1',
            'payment_status' => PaymentStatus::Paid,
            'paid_at' => '2026-09-07 12:00:00',
            'final_amount' => 1100,
            'transaction_fee' => 100,
        ]);

        $path = SettlementFixture::build('2026-09-07 to 2026-09-07', '11.00', '1.00', '10.00', [
            ['transaction_id' => 'tx-shared-1', 'reference' => 'PG-HITPAY1', 'amount' => '11.00', 'fee' => '1.00', 'net' => '10.00', 'settled_on' => '2026-09-07 12:32'],
        ]);

        $result = $this->ingest($path);

        $this->assertSame(0, $result->newlyMatchedCount);
        $this->assertSame(1, $result->newlyUnmatchedCount);
        $recorded = SettledTransaction::query()->firstOrFail();
        $this->assertSame(['chip', 'tx-shared-1', null], [$recorded->gateway, $recorded->payment_ref, $recorded->matched_type]);
        $this->assertSame('chip', $result->settlement->gateway);

        unlink($path);
    }

    /** ADR-127 F2: the fee CHIP reported at payment rides along, so the page can show where the file's fee differs. */
    public function test_the_fee_chip_reported_at_payment_is_kept_beside_the_files_fee(): void
    {
        Order::factory()->create([
            'order_number' => 'PG-FEE1', 'payment_gateway' => 'chip', 'payment_ref' => 'tx-fee-1',
            'payment_status' => PaymentStatus::Paid, 'paid_at' => '2026-09-07 12:00:00',
            'final_amount' => 1100, 'transaction_fee' => 100, 'gateway_fee_sen' => 87,
        ]);
        $path = SettlementFixture::build('2026-09-07 to 2026-09-07', '11.00', '1.00', '10.00', [
            ['transaction_id' => 'tx-fee-1', 'reference' => 'PG-FEE1', 'amount' => '11.00', 'fee' => '1.00', 'net' => '10.00', 'settled_on' => '2026-09-07 12:32'],
        ]);

        $this->ingest($path);

        $recorded = SettledTransaction::query()->where('transaction_id', 'tx-fee-1')->sole();
        $this->assertSame(87, $recorded->reported_fee_sen);
        $this->assertSame(100, $recorded->fee_sen);

        unlink($path);
    }

    public function test_matches_a_transaction_to_a_paid_membership_checkout_attempt(): void
    {
        $attempt = $this->paidMembershipAttempt(['payment_ref' => 'tx-membership-1']);

        $path = SettlementFixture::build('2026-09-07 to 2026-09-07', '10.00', '1.00', '9.00', [
            ['transaction_id' => 'tx-membership-1', 'reference' => $attempt->subscription_number, 'amount' => '10.00', 'fee' => '1.00', 'net' => '9.00', 'settled_on' => '2026-09-07 12:32'],
        ]);

        $this->ingest($path, 'settlement.xlsx');

        $recorded = SettledTransaction::query()->where('transaction_id', 'tx-membership-1')->first();
        $this->assertSame(SettlementMatchType::MembershipCheckoutAttempt, $recorded->matched_type);
        $this->assertSame($attempt->id, $recorded->matched_id);

        unlink($path);
    }

    public function test_matches_a_transaction_to_a_paid_wallet_topup_attempt(): void
    {
        $topup = $this->paidWalletTopupAttempt(['chip_payment_ref' => 'tx-wallet-1']);

        $path = SettlementFixture::build('2026-09-07 to 2026-09-07', '10.00', '1.00', '9.00', [
            ['transaction_id' => 'tx-wallet-1', 'reference' => $topup->reference, 'amount' => '10.00', 'fee' => '1.00', 'net' => '9.00', 'settled_on' => '2026-09-07 12:32'],
        ]);

        $this->ingest($path, 'settlement.xlsx');

        $recorded = SettledTransaction::query()->where('transaction_id', 'tx-wallet-1')->first();
        $this->assertSame(SettlementMatchType::WalletTopupAttempt, $recorded->matched_type);
        $this->assertSame($topup->id, $recorded->matched_id);

        unlink($path);
    }

    /**
     * Found live testing this session: a settlement with zero matched
     * transactions (nothing to gross-compare) used to show a clean
     * `matched` status — misleading, since an unmatched transaction is
     * real money CHIP reports settled that this platform can't identify
     * at all, just as serious a reconciliation failure as a gross
     * mismatch. Fixed as an ADR-110 addendum revision, same day.
     */
    public function test_records_an_unmatched_transaction_with_no_local_record(): void
    {
        $path = SettlementFixture::build('2026-09-07 to 2026-09-07', '5.00', '0.50', '4.50', [
            ['transaction_id' => 'tx-orphan', 'reference' => 'UNKNOWN', 'amount' => '5.00', 'fee' => '0.50', 'net' => '4.50', 'settled_on' => '2026-09-07 12:32'],
        ]);

        $result = $this->ingest($path, 'settlement.xlsx');

        $this->assertSame(0, $result->newlyMatchedCount);
        $this->assertSame(1, $result->newlyUnmatchedCount);
        $this->assertSame(['tx-orphan'], $result->unmatchedTransactionIds);
        $this->assertSame('variance', $result->settlement->status);

        $recorded = SettledTransaction::query()->where('transaction_id', 'tx-orphan')->first();
        $this->assertNull($recorded->matched_type);
        $this->assertNull($recorded->matched_id);

        unlink($path);
    }

    /**
     * The core fix this ADR's same-day addendum exists for: re-uploading
     * the exact same file must never double-count. Item 120: it is now
     * refused outright, so no empty settlement row or second file is left.
     */
    public function test_re_uploading_the_same_file_is_refused_and_records_nothing(): void
    {
        Order::factory()->create(['payment_gateway' => 'chip', 'payment_ref' => 'tx-dup', 'payment_status' => PaymentStatus::Paid, 'paid_at' => '2026-09-07 12:00:00']);

        $path = SettlementFixture::build('2026-09-07 to 2026-09-07', '11.00', '1.00', '10.00', [
            ['transaction_id' => 'tx-dup', 'reference' => 'PG-X', 'amount' => '11.00', 'fee' => '1.00', 'net' => '10.00', 'settled_on' => '2026-09-07 12:32'],
        ]);

        $first = $this->ingest($path);
        $this->assertSame(1, $first->newlyMatchedCount);

        $message = $this->refusal(fn () => $this->ingest($path));

        $this->assertStringContainsString("settlement #{$first->settlement->id}", $message);
        $this->assertSame(1, SettledTransaction::query()->count());
        $this->assertSame(1, PaymentSettlement::query()->count());
        $this->assertCount(1, Storage::disk(config('filesystems.accounting_disk'))->allFiles());

        unlink($path);
    }

    /** A re-export of a period already uploaded has different bytes but nothing new: also refused. */
    public function test_a_re_export_with_no_new_transaction_is_refused(): void
    {
        $tx = ['transaction_id' => 'tx-reexport', 'reference' => 'PG-X', 'amount' => '11.00', 'fee' => '1.00', 'net' => '10.00', 'settled_on' => '2026-09-07 12:32'];
        $original = SettlementFixture::build('2026-09-07 to 2026-09-07', '11.00', '1.00', '10.00', [$tx]);
        $reExport = SettlementFixture::build('2026-09-07 to 2026-09-07', '11.00', '1.00', '10.00', [$tx], sheetName: 'Card');
        $this->assertNotSame(hash_file('sha256', $original), hash_file('sha256', $reExport));

        $this->ingest($original, 'settlements-20260907120000.xlsx');
        $this->refusal(fn () => $this->ingest($reExport, 'settlements-20260908090000.xlsx'));

        $this->assertSame(1, PaymentSettlement::query()->count());

        unlink($original);
        unlink($reExport);
    }

    /** Item 120: the original is kept under its payout month (date_to), with the hash of what was reconciled. */
    public function test_the_original_file_is_kept_under_its_date_to_month_with_its_hash(): void
    {
        $path = SettlementFixture::build('2026-09-28 to 2026-10-02', '11.00', '1.00', '10.00', [
            ['transaction_id' => 'tx-keep', 'reference' => 'PG-X', 'amount' => '11.00', 'fee' => '1.00', 'net' => '10.00', 'settled_on' => '2026-10-02 12:32'],
        ]);

        $settlement = $this->ingest($path, 'settlements-20261002.xlsx')->settlement;

        $this->assertStringStartsWith('accounting/chip-settlements/2026/10/', $settlement->file_path);
        $this->assertSame(hash_file('sha256', $path), $settlement->file_sha256);
        $this->assertSame('settlements-20261002.xlsx', $settlement->original_filename);
        Storage::disk(config('filesystems.accounting_disk'))->assertExists($settlement->file_path);

        unlink($path);
    }

    public function test_a_file_that_is_not_a_chip_export_is_refused_not_a_500(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'bad').'.xlsx';
        file_put_contents($path, 'not a spreadsheet');

        $this->refusal(fn () => $this->ingest($path));
        $this->assertSame(0, PaymentSettlement::query()->count());
        $this->assertSame([], Storage::disk(config('filesystems.accounting_disk'))->allFiles());

        unlink($path);
    }

    /**
     * A second file whose date range overlaps the first must also skip
     * the overlapping transaction — the dedup key is the transaction's
     * own identity, never the upload's date range.
     */
    private function closeMonth(string $periodMonth): void
    {
        AccountingPeriodClose::query()->create([
            'period_month' => $periodMonth,
            'operating_profit_sen' => 0, 'prior_adjustment_sen' => 0, 'allocated_sen' => 0,
            'profit_lines' => [], 'cash_balances' => [], 'equation' => [], 'gap_sen' => 0,
            'closed_by' => AdminUser::factory()->create()->id,
        ]);
    }

    /** ADR-083 2026-11-25 addendum, decision 8: a closed month can't take a new settled transaction. */
    public function test_a_file_with_a_new_transaction_settled_in_a_closed_month_is_refused_and_records_nothing(): void
    {
        $this->closeMonth('2026-09-01');
        $path = SettlementFixture::build('2026-09-30 to 2026-10-01', '22.00', '2.00', '20.00', [
            ['transaction_id' => 'tx-sep-30', 'reference' => 'PG-A', 'amount' => '11.00', 'fee' => '1.00', 'net' => '10.00', 'settled_on' => '2026-09-30 12:00'],
            ['transaction_id' => 'tx-oct-1', 'reference' => 'PG-B', 'amount' => '11.00', 'fee' => '1.00', 'net' => '10.00', 'settled_on' => '2026-10-01 09:00'],
        ]);

        $message = $this->refusal(fn () => $this->ingest($path));

        $this->assertStringContainsString('2026-09-30', $message);
        $this->assertStringContainsString('reopen', strtolower($message));
        $this->assertSame(0, PaymentSettlement::query()->count());
        $this->assertSame(0, SettledTransaction::query()->count());
        $this->assertSame([], Storage::disk(config('filesystems.accounting_disk'))->allFiles());

        unlink($path);
    }

    public function test_a_closed_months_transaction_already_reconciled_does_not_block_the_next_file(): void
    {
        $week1 = SettlementFixture::build('2026-09-24 to 2026-09-30', '11.00', '1.00', '10.00', [
            ['transaction_id' => 'tx-sep-30', 'reference' => 'PG-A', 'amount' => '11.00', 'fee' => '1.00', 'net' => '10.00', 'settled_on' => '2026-09-30 12:00'],
        ]);
        $week2 = SettlementFixture::build('2026-09-30 to 2026-10-01', '22.00', '2.00', '20.00', [
            ['transaction_id' => 'tx-sep-30', 'reference' => 'PG-A', 'amount' => '11.00', 'fee' => '1.00', 'net' => '10.00', 'settled_on' => '2026-09-30 12:00'],
            ['transaction_id' => 'tx-oct-1', 'reference' => 'PG-B', 'amount' => '11.00', 'fee' => '1.00', 'net' => '10.00', 'settled_on' => '2026-10-01 09:00'],
        ]);
        $this->ingest($week1, 'week1.xlsx');
        $this->closeMonth('2026-09-01');

        $result = $this->ingest($week2, 'week2.xlsx');

        $this->assertSame(1, $result->alreadyReconciledSkippedCount);
        $this->assertSame(2, SettledTransaction::query()->count());

        unlink($week1);
        unlink($week2);
    }

    public function test_an_overlapping_date_range_file_also_skips_the_shared_transaction(): void
    {
        Order::factory()->create(['payment_gateway' => 'chip', 'payment_ref' => 'tx-week1-day7', 'payment_status' => PaymentStatus::Paid, 'paid_at' => '2026-09-07 12:00:00']);
        Order::factory()->create(['payment_gateway' => 'chip', 'payment_ref' => 'tx-week2-day8', 'payment_status' => PaymentStatus::Paid, 'paid_at' => '2026-09-08 12:00:00']);

        $week1 = SettlementFixture::build('2026-09-01 to 2026-09-07', '11.00', '1.00', '10.00', [
            ['transaction_id' => 'tx-week1-day7', 'reference' => 'PG-A', 'amount' => '11.00', 'fee' => '1.00', 'net' => '10.00', 'settled_on' => '2026-09-07 12:32'],
        ]);
        $week2 = SettlementFixture::build('2026-09-07 to 2026-09-08', '22.00', '2.00', '20.00', [
            ['transaction_id' => 'tx-week1-day7', 'reference' => 'PG-A', 'amount' => '11.00', 'fee' => '1.00', 'net' => '10.00', 'settled_on' => '2026-09-07 12:32'],
            ['transaction_id' => 'tx-week2-day8', 'reference' => 'PG-B', 'amount' => '11.00', 'fee' => '1.00', 'net' => '10.00', 'settled_on' => '2026-09-08 09:00'],
        ]);

        $this->ingest($week1, 'week1.xlsx');
        $overlap = $this->ingest($week2, 'week2.xlsx');

        $this->assertSame(1, $overlap->newlyMatchedCount); // only tx-week2-day8 is genuinely new
        $this->assertSame(1, $overlap->alreadyReconciledSkippedCount); // tx-week1-day7 already reconciled by week1's upload

        unlink($week1);
        unlink($week2);
    }

    /**
     * PRD §16 item 197: consecutive CHIP exports share their boundary day,
     * and the shared transaction is reconciled by the first upload only.
     * Its fee must reach the month's payment processing line once, not a
     * second time through the later file's own fee total. Found on prod:
     * November 2026 showed -RM14.81 for a real -RM0.03.
     */
    public function test_an_overlapping_files_shared_transaction_fee_counts_once_in_payment_processing(): void
    {
        Order::factory()->create(['payment_gateway' => 'chip', 'payment_ref' => 'tx-day7', 'payment_status' => PaymentStatus::Paid, 'paid_at' => '2026-09-07 12:00:00', 'final_amount' => 1100, 'transaction_fee' => 100]);
        Order::factory()->create(['payment_gateway' => 'chip', 'payment_ref' => 'tx-day8', 'payment_status' => PaymentStatus::Paid, 'paid_at' => '2026-09-08 12:00:00', 'final_amount' => 1100, 'transaction_fee' => 100]);

        $week1 = SettlementFixture::build('2026-09-01 to 2026-09-07', '11.00', '1.00', '10.00', [
            ['transaction_id' => 'tx-day7', 'reference' => 'PG-A', 'amount' => '11.00', 'fee' => '1.00', 'net' => '10.00', 'settled_on' => '2026-09-07 12:32'],
        ]);
        $week2 = SettlementFixture::build('2026-09-07 to 2026-09-08', '22.00', '2.00', '20.00', [
            ['transaction_id' => 'tx-day7', 'reference' => 'PG-A', 'amount' => '11.00', 'fee' => '1.00', 'net' => '10.00', 'settled_on' => '2026-09-07 12:32'],
            ['transaction_id' => 'tx-day8', 'reference' => 'PG-B', 'amount' => '11.00', 'fee' => '1.00', 'net' => '10.00', 'settled_on' => '2026-09-08 09:00'],
        ]);

        $this->ingest($week1, 'week1.xlsx');
        $this->ingest($week2, 'week2.xlsx');

        // Customers paid RM1.00 per transaction and CHIP took RM1.00: no gain, no loss.
        $this->assertSame(0, (new MonthlyAccountingSummaryService)->forPeriod(2026, 9)['payment_processing_gain_loss_sen']);

        unlink($week1);
        unlink($week2);
    }

    /**
     * ADR-110 PR-B addendum (automatic reconciliation) — `matched_*`
     * sums ONLY the transactions actually matched in THIS file, never a
     * calendar-window query (the bug this addendum fixes — see
     * `docs/adr.md`'s ADR-110 entry). A second order paid in the same
     * window but absent from the file must not inflate `matched_gross_sen`.
     */
    public function test_matched_totals_sum_only_transactions_actually_in_this_file(): void
    {
        Order::factory()->create(['payment_gateway' => 'chip', 'payment_ref' => 'tx-in-file', 'payment_status' => PaymentStatus::Paid, 'paid_at' => '2026-09-07 12:00:00', 'final_amount' => 1100, 'transaction_fee' => 100]);
        // Paid the same day, same window — but never appears in the uploaded file (e.g. still awaiting T+1/T+2 settlement).
        Order::factory()->create(['payment_gateway' => 'chip', 'payment_ref' => 'tx-not-in-file', 'payment_status' => PaymentStatus::Paid, 'paid_at' => '2026-09-07 13:00:00', 'final_amount' => 99999, 'transaction_fee' => 9999]);

        $path = SettlementFixture::build('2026-09-07 to 2026-09-07', '11.00', '1.00', '10.00', [
            ['transaction_id' => 'tx-in-file', 'reference' => 'PG-X', 'amount' => '11.00', 'fee' => '1.00', 'net' => '10.00', 'settled_on' => '2026-09-07 12:32'],
        ]);
        $result = $this->ingest($path, 'settlement.xlsx');

        $this->assertSame(1100, $result->settlement->matched_gross_sen);
        $this->assertSame(100, $result->settlement->matched_fee_sen);
        $this->assertSame(1000, $result->settlement->matched_net_sen);
        $this->assertSame('matched', $result->settlement->status);

        unlink($path);
    }

    /**
     * A sandbox order's `payment_ref` must never match a real CHIP
     * settlement transaction — sandbox never calls the real gateway, so
     * a real file's transaction_id colliding with one is never a
     * genuine match.
     */
    public function test_a_sandbox_order_is_never_matched(): void
    {
        Order::factory()->create(['payment_gateway' => 'chip', 'payment_ref' => 'tx-sandbox', 'payment_status' => PaymentStatus::Paid, 'paid_at' => '2026-09-07 12:00:00', 'final_amount' => 1100, 'is_test' => true]);

        $path = SettlementFixture::build('2026-09-07 to 2026-09-07', '11.00', '1.00', '10.00', [
            ['transaction_id' => 'tx-sandbox', 'reference' => 'PG-X', 'amount' => '11.00', 'fee' => '1.00', 'net' => '10.00', 'settled_on' => '2026-09-07 12:32'],
        ]);
        $result = $this->ingest($path, 'settlement.xlsx');

        $this->assertSame(0, $result->newlyMatchedCount);
        $this->assertSame(1, $result->newlyUnmatchedCount);

        unlink($path);
    }

    /**
     * `status` is fully computed, never admin-typed — the core fix this
     * addendum exists for. A gross mismatch between CHIP's own file and
     * our own record for the SAME matched transaction is a genuine
     * anomaly (data corruption, wrong match); a fee-level difference is
     * normal (CHIP's real MDR fee vs our own assumption) and must never
     * trigger `variance` on its own — see `MonthlyAccountingSummaryServiceTest`
     * for where that fee gap is correctly booked instead.
     */
    public function test_status_is_variance_when_a_matched_transactions_gross_disagrees(): void
    {
        Order::factory()->create(['payment_gateway' => 'chip', 'payment_ref' => 'tx-wrong-gross', 'payment_status' => PaymentStatus::Paid, 'paid_at' => '2026-09-07 12:00:00', 'final_amount' => 1000, 'transaction_fee' => 100]);

        $path = SettlementFixture::build('2026-09-07 to 2026-09-07', '11.00', '1.00', '10.00', [
            // CHIP's file says amount 1100 sen; our own record says 1000 sen gross — a genuine mismatch.
            ['transaction_id' => 'tx-wrong-gross', 'reference' => 'PG-X', 'amount' => '11.00', 'fee' => '1.00', 'net' => '10.00', 'settled_on' => '2026-09-07 12:32'],
        ]);
        $result = $this->ingest($path, 'settlement.xlsx');

        $this->assertSame('variance', $result->settlement->status);

        unlink($path);
    }

    /**
     * A fee-only difference (our assumed transaction_fee vs CHIP's real
     * MDR) is normal and must never flip status to `variance` on its
     * own — gross agreeing is the only thing that matters for `status`.
     */
    public function test_status_stays_matched_when_only_the_fee_assumption_differs(): void
    {
        // Our own fee assumption (100 sen) differs from CHIP's real fee (150 sen) — gross still agrees at 1100.
        Order::factory()->create(['payment_gateway' => 'chip', 'payment_ref' => 'tx-fee-diff', 'payment_status' => PaymentStatus::Paid, 'paid_at' => '2026-09-07 12:00:00', 'final_amount' => 1100, 'transaction_fee' => 100]);

        $path = SettlementFixture::build('2026-09-07 to 2026-09-07', '11.00', '1.50', '9.50', [
            ['transaction_id' => 'tx-fee-diff', 'reference' => 'PG-X', 'amount' => '11.00', 'fee' => '1.50', 'net' => '9.50', 'settled_on' => '2026-09-07 12:32'],
        ]);
        $result = $this->ingest($path, 'settlement.xlsx');

        $this->assertSame('matched', $result->settlement->status);

        unlink($path);
    }

    public function test_paid_but_not_settled_lists_a_chip_paid_order_missing_from_every_file(): void
    {
        Order::factory()->create(['order_number' => 'PG-MISSING', 'payment_gateway' => 'chip', 'payment_ref' => 'tx-never-settled', 'payment_status' => PaymentStatus::Paid, 'paid_at' => '2026-09-07 12:00:00', 'final_amount' => 500]);

        $rows = $this->service()->paidButNotSettled(Carbon::parse('2026-09-07'), Carbon::parse('2026-09-07'), 'chip')['rows'];

        $this->assertCount(1, $rows);
        $this->assertSame('PG-MISSING', $rows[0]['reference']);
        $this->assertSame(500, $rows[0]['amount_sen']);
    }

    public function test_a_file_with_no_transactions_is_refused(): void
    {
        $path = SettlementFixture::build('2026-09-07 to 2026-09-07', '0.00', '0.00', '0.00', []);

        $this->assertSame('This settlement file has no transactions.', $this->refusal(fn () => $this->ingest($path)));
        $this->assertSame(0, PaymentSettlement::query()->count());

        unlink($path);
    }
}
