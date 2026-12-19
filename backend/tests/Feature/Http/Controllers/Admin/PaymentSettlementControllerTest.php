<?php

namespace Tests\Feature\Http\Controllers\Admin;

use App\Models\AdminUser;
use App\Models\Order;
use App\Models\PaymentSettlement;
use App\Models\SettledTransaction;
use App\Services\Order\PaymentStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Support\SettlementFixture;
use Tests\TestCase;

class PaymentSettlementControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Item 120: an upload now keeps the file; never write it to the real local disk.
        Storage::fake(config('filesystems.accounting_disk'));
    }

    private function actingAsAdmin(): AdminUser
    {
        $admin = AdminUser::factory()->create(['role' => 'super_admin']);
        Sanctum::actingAs($admin);

        return $admin;
    }

    public function test_store_ingests_the_uploaded_file_and_returns_the_reconciliation_result(): void
    {
        $this->actingAsAdmin();

        Order::factory()->create([
            'order_number' => 'PG-UPLOADTEST',
            'payment_gateway' => 'chip',
            'payment_ref' => 'tx-upload-1',
            'payment_status' => PaymentStatus::Paid,
            'paid_at' => '2026-09-07 12:00:00',
            'final_amount' => 1100,
            'transaction_fee' => 100,
        ]);

        $path = SettlementFixture::build('2026-09-07 to 2026-09-07', '11.00', '1.00', '10.00', [
            ['transaction_id' => 'tx-upload-1', 'reference' => 'PG-UPLOADTEST', 'amount' => '11.00', 'fee' => '1.00', 'net' => '10.00', 'settled_on' => '2026-09-07 12:32'],
        ]);
        $file = new UploadedFile($path, 'settlement.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

        $response = $this->postJson('/api/accounting/settlements', ['file' => $file])->assertCreated();

        $response->assertJsonPath('newly_matched_count', 1);
        $response->assertJsonPath('settlement.date_from', '2026-09-07');
        $this->assertSame(1, PaymentSettlement::query()->count());

        unlink($path);
    }

    public function test_store_rejects_a_non_xlsx_file(): void
    {
        $this->actingAsAdmin();

        $file = UploadedFile::fake()->create('settlement.pdf', 10, 'application/pdf');

        $this->postJson('/api/accounting/settlements', ['file' => $file])->assertStatus(422);
    }

    /**
     * Found live testing this session: `settled_on` serialized as a full
     * `...T00:00:00.000000Z` datetime instead of a plain date, same bug
     * `PaymentSettlement.date_from`/`date_to` already had (fixed via a
     * `date:Y-m-d` cast, not the bare `date` cast).
     */
    public function test_show_serializes_settled_on_as_a_plain_date(): void
    {
        $this->actingAsAdmin();

        Order::factory()->create([
            'order_number' => 'PG-SHOWTEST',
            'payment_gateway' => 'chip',
            'payment_ref' => 'tx-show-1',
            'payment_status' => PaymentStatus::Paid,
            'paid_at' => '2026-09-07 12:00:00',
            'final_amount' => 1100,
            'transaction_fee' => 100,
        ]);
        $path = SettlementFixture::build('2026-09-07 to 2026-09-07', '11.00', '1.00', '10.00', [
            ['transaction_id' => 'tx-show-1', 'reference' => 'PG-SHOWTEST', 'amount' => '11.00', 'fee' => '1.00', 'net' => '10.00', 'settled_on' => '2026-09-07 12:32'],
        ]);
        $file = new UploadedFile($path, 'settlement.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
        $settlementId = $this->postJson('/api/accounting/settlements', ['file' => $file])->json('settlement.id');
        unlink($path);

        $response = $this->getJson("/api/accounting/settlements/{$settlementId}")->assertOk();

        $response->assertJsonPath('transactions.data.0.settled_on', '2026-09-07');
    }

    /**
     * Founder-reported live: a real `variance` settlement made no sense
     * at a glance (Expected Net far above File/Bank) until it was traced
     * to CHIP-paid orders/top-ups still awaiting T+1/T+2 settlement.
     * `show()` now surfaces this on every view, not just the upload's
     * own transient response.
     */
    public function test_show_surfaces_paid_but_not_settled_recomputed_live(): void
    {
        $this->actingAsAdmin();

        Order::factory()->create([
            'order_number' => 'PG-STILLPENDING',
            'payment_gateway' => 'chip',
            'payment_ref' => 'tx-not-in-file',
            'payment_status' => PaymentStatus::Paid,
            'paid_at' => '2026-09-07 12:00:00',
            'final_amount' => 5000,
        ]);
        $settlementId = PaymentSettlement::query()->create($this->settlementAttributes(['date_from' => '2026-09-07', 'date_to' => '2026-09-07']))->id;

        $response = $this->getJson("/api/accounting/settlements/{$settlementId}")->assertOk();

        $response->assertJsonPath('paid_but_not_settled.0.reference', 'PG-STILLPENDING');
        $response->assertJsonPath('paid_but_not_settled.0.amount_sen', 5000);
    }

    public function test_index_lists_settlements_newest_first(): void
    {
        $this->actingAsAdmin();
        PaymentSettlement::query()->create($this->settlementAttributes(['date_from' => '2026-09-01', 'date_to' => '2026-09-07']));
        PaymentSettlement::query()->create($this->settlementAttributes(['date_from' => '2026-09-08', 'date_to' => '2026-09-14']));

        $response = $this->getJson('/api/accounting/settlements')->assertOk();

        $this->assertSame('2026-09-08', $response->json('data.0.date_from'));
    }

    /** ADR-022 2026-12-05 review, decision 1: a tab per gateway, each with its own settlements and source. */
    public function test_index_filters_by_gateway_and_lists_every_gateways_settlement_source(): void
    {
        $this->actingAsAdmin();
        PaymentSettlement::query()->create($this->settlementAttributes(['date_from' => '2026-09-01', 'date_to' => '2026-09-07']));
        PaymentSettlement::query()->create($this->settlementAttributes(['gateway' => 'hitpay', 'date_from' => '2026-09-08', 'date_to' => '2026-09-09']));

        $response = $this->getJson('/api/accounting/settlements?gateway=hitpay')->assertOk();

        $this->assertSame(['hitpay'], array_column($response->json('data'), 'gateway'));
        $this->assertSame(
            [['key' => 'chip', 'name' => 'CHIP', 'settlement_source' => 'upload'], ['key' => 'curlec', 'name' => 'Curlec', 'settlement_source' => 'sync'], ['key' => 'fiuu', 'name' => 'Fiuu', 'settlement_source' => 'sync'], ['key' => 'hitpay', 'name' => 'HitPay', 'settlement_source' => 'sync']],
            $response->json('gateways'),
        );
    }

    /** ADR-083 2026-12-07 addendum: the page's summary strip and its "With a difference" pill. */
    public function test_index_counts_every_status_of_the_gateway_and_filters_by_status(): void
    {
        $this->actingAsAdmin();
        PaymentSettlement::query()->create($this->settlementAttributes(['date_from' => '2026-09-01', 'date_to' => '2026-09-01', 'status' => 'matched']));
        PaymentSettlement::query()->create($this->settlementAttributes(['date_from' => '2026-09-02', 'date_to' => '2026-09-02', 'status' => 'matched']));
        PaymentSettlement::query()->create($this->settlementAttributes(['date_from' => '2026-09-03', 'date_to' => '2026-09-03', 'status' => 'variance']));
        PaymentSettlement::query()->create($this->settlementAttributes(['gateway' => 'hitpay', 'status' => 'variance']));

        $all = $this->getJson('/api/accounting/settlements?gateway=chip')->assertOk();
        $this->assertSame(3, $all->json('total'));
        $this->assertSame(['pending' => 0, 'matched' => 2, 'variance' => 1, 'accepted' => 0], $all->json('status_counts'));
        $this->assertSame('2026-09-03', $all->json('latest_to'));

        $variance = $this->getJson('/api/accounting/settlements?gateway=chip&status=variance')->assertOk();
        $this->assertSame(['2026-09-03'], array_column($variance->json('data'), 'date_from'));
        // The strip counts the whole gateway, whatever the pill shows.
        $this->assertSame(['pending' => 0, 'matched' => 2, 'variance' => 1, 'accepted' => 0], $variance->json('status_counts'));

        $this->getJson('/api/accounting/settlements?gateway=chip&status=nonsense')->assertUnprocessable();
    }

    public function test_index_paginates_at_25_per_page_by_default(): void
    {
        $this->actingAsAdmin();
        for ($i = 0; $i < 30; $i++) {
            PaymentSettlement::query()->create($this->settlementAttributes([
                'date_from' => now()->subDays($i * 7)->toDateString(),
                'date_to' => now()->subDays($i * 7)->addDays(6)->toDateString(),
            ]));
        }

        $response = $this->getJson('/api/accounting/settlements')->assertOk();

        $this->assertCount(25, $response->json('data'));
        $this->assertSame(30, $response->json('total'));
        $this->assertSame(2, $response->json('last_page'));
    }

    public function test_show_paginates_transactions_at_25_per_page_by_default(): void
    {
        $this->actingAsAdmin();
        $settlement = PaymentSettlement::query()->create($this->settlementAttributes());

        $rows = [];
        for ($i = 0; $i < 30; $i++) {
            $rows[] = [
                'gateway' => 'chip',
                'transaction_id' => 'tx-'.$i,
                'payment_ref' => 'tx-'.$i,
                'matched_type' => null,
                'matched_id' => null,
                'amount_sen' => 100,
                'fee_sen' => 10,
                'net_amount_sen' => 90,
                'acquirer' => 'fpx',
                'settled_on' => '2026-09-07',
                'payment_settlement_id' => $settlement->id,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }
        SettledTransaction::query()->insert($rows);

        $response = $this->getJson("/api/accounting/settlements/{$settlement->id}")->assertOk();

        $this->assertCount(25, $response->json('transactions.data'));
        $this->assertSame(30, $response->json('transactions.total'));
    }

    /**
     * ADR-110 PR-B addendum (automatic reconciliation) — a purely
     * optional founder annotation, never derived from `matched_net_sen`/
     * `file_net_sen`, and never touches `status` (computed, read-only —
     * confirmed unchanged by this same update).
     */
    public function test_update_records_the_founders_own_bank_figure_without_touching_status(): void
    {
        $this->actingAsAdmin();
        $settlement = PaymentSettlement::query()->create($this->settlementAttributes(['status' => 'variance']));

        $response = $this->patchJson("/api/accounting/settlements/{$settlement->id}", [
            'actual_bank_amount_sen' => 1000,
            'variance_note' => 'Checked against September bank statement, all good.',
        ])->assertOk();

        $response->assertJsonPath('actual_bank_amount_sen', 1000);
        $response->assertJsonPath('variance_note', 'Checked against September bank statement, all good.');
        $response->assertJsonPath('status', 'variance'); // untouched
    }

    public function test_update_ignores_a_status_field_if_sent(): void
    {
        $this->actingAsAdmin();
        $settlement = PaymentSettlement::query()->create($this->settlementAttributes(['status' => 'matched']));

        $this->patchJson("/api/accounting/settlements/{$settlement->id}", [
            'actual_bank_amount_sen' => 500,
            'status' => 'variance',
        ])->assertOk();

        $this->assertSame('matched', $settlement->fresh()->status);
    }

    // ── ADR-083 2026-09-28 addendum: cross-window date-range view ───────

    public function test_transactions_returns_matched_chip_transactions_across_windows_in_a_date_range(): void
    {
        $this->actingAsAdmin();
        $windowA = PaymentSettlement::query()->create($this->settlementAttributes(['date_from' => '2026-09-01', 'date_to' => '2026-09-07']));
        $windowB = PaymentSettlement::query()->create($this->settlementAttributes(['date_from' => '2026-09-08', 'date_to' => '2026-09-14']));
        $inRange = SettledTransaction::query()->create([
            'gateway' => 'chip', 'transaction_id' => 'tx-in-range', 'payment_ref' => 'tx-in-range', 'amount_sen' => 1100, 'fee_sen' => 100, 'net_amount_sen' => 1000,
            'acquirer' => 'FPX', 'settled_on' => '2026-09-09', 'payment_settlement_id' => $windowB->id,
        ]);
        SettledTransaction::query()->create([
            'gateway' => 'chip', 'transaction_id' => 'tx-out-of-range', 'payment_ref' => 'tx-out-of-range', 'amount_sen' => 500, 'fee_sen' => 50, 'net_amount_sen' => 450,
            'acquirer' => 'FPX', 'settled_on' => '2026-08-20', 'payment_settlement_id' => $windowA->id,
        ]);

        $response = $this->getJson('/api/accounting/settlements/transactions?from=2026-09-08&to=2026-09-14')->assertOk();

        $rows = collect($response->json('data'));
        $this->assertCount(1, $rows);
        $this->assertSame('tx-in-range', $rows->first()['transaction_id']);
        $this->assertSame($windowB->id, $rows->first()['payment_settlement_id']);
    }

    public function test_transactions_spans_multiple_windows_in_one_date_range(): void
    {
        $this->actingAsAdmin();
        $windowA = PaymentSettlement::query()->create($this->settlementAttributes(['date_from' => '2026-09-01', 'date_to' => '2026-09-07']));
        $windowB = PaymentSettlement::query()->create($this->settlementAttributes(['date_from' => '2026-09-08', 'date_to' => '2026-09-14']));
        SettledTransaction::query()->create([
            'gateway' => 'chip', 'transaction_id' => 'tx-window-a', 'payment_ref' => 'tx-window-a', 'amount_sen' => 1100, 'fee_sen' => 100, 'net_amount_sen' => 1000,
            'acquirer' => 'FPX', 'settled_on' => '2026-09-05', 'payment_settlement_id' => $windowA->id,
        ]);
        SettledTransaction::query()->create([
            'gateway' => 'chip', 'transaction_id' => 'tx-window-b', 'payment_ref' => 'tx-window-b', 'amount_sen' => 2200, 'fee_sen' => 200, 'net_amount_sen' => 2000,
            'acquirer' => 'FPX', 'settled_on' => '2026-09-10', 'payment_settlement_id' => $windowB->id,
        ]);

        $response = $this->getJson('/api/accounting/settlements/transactions?from=2026-09-01&to=2026-09-14')->assertOk();

        $ids = collect($response->json('data'))->pluck('transaction_id');
        $this->assertTrue($ids->contains('tx-window-a'));
        $this->assertTrue($ids->contains('tx-window-b'));
    }

    public function test_transactions_is_paginated(): void
    {
        $this->actingAsAdmin();
        $window = PaymentSettlement::query()->create($this->settlementAttributes());
        for ($i = 1; $i <= 3; $i++) {
            SettledTransaction::query()->create([
                'gateway' => 'chip', 'transaction_id' => "tx-page-{$i}", 'payment_ref' => "tx-page-{$i}", 'amount_sen' => 1100, 'fee_sen' => 100, 'net_amount_sen' => 1000,
                'acquirer' => 'FPX', 'settled_on' => '2026-09-07', 'payment_settlement_id' => $window->id,
            ]);
        }

        $response = $this->getJson('/api/accounting/settlements/transactions?per_page=2')->assertOk();

        $this->assertCount(2, $response->json('data'));
        $this->assertSame(3, $response->json('total'));
    }

    /**
     * @return array<string, mixed>
     */
    private function settlementAttributes(array $overrides = []): array
    {
        return array_merge([
            'gateway' => 'chip',
            'date_from' => '2026-09-07',
            'date_to' => '2026-09-07',
            'matched_gross_sen' => 1100,
            'matched_fee_sen' => 100,
            'matched_net_sen' => 1000,
            'file_gross_sen' => 1100,
            'file_fee_sen' => 100,
            'file_net_sen' => 1000,
            'status' => 'pending',
            'original_filename' => 'settlement.xlsx',
        ], $overrides);
    }
}
