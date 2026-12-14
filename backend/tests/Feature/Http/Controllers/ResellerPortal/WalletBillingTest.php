<?php

namespace Tests\Feature\Http\Controllers\ResellerPortal;

use App\Models\Affiliate;
use App\Models\AffiliateUser;
use App\Models\PaymentMethod;
use App\Models\Reseller;
use App\Models\ResellerTier;
use App\Models\WalletTopupAttempt;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Services\Reseller\ResellerWalletService;
use App\Services\Reseller\WalletTopupAttemptStatus;
use App\Services\Reseller\WalletTopupEndCause;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * ADR-131 2026-11-26 addendum: the portal's Billing tab lists every payment
 * attempt and every admin manual credit, newest first, built from the same
 * definitions as the receipt; ADR-135 2026-11-26 addendum: why an attempt
 * ended is stored.
 */
class WalletBillingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        PaymentMethod::query()->create([
            'channel_code' => 'fpx', 'label' => 'Online Banking (FPX)', 'category' => 'fpx', 'gateway' => 'chip',
            'is_active' => true, 'percentage_rate' => 0.0, 'flat_fee_minor' => 100,
        ]);
    }

    private function reseller(string $name = 'Billing Reseller'): Reseller
    {
        $reseller = Reseller::query()->create(['business_name' => $name, 'is_active' => true, 'reseller_tier_id' => ResellerTier::query()->create(['name' => 'Gold '.Str::random(4), 'markup_percent' => 5, 'is_active' => true, 'sort_order' => 1])->id]);
        app(LedgerService::class)->openAccount(LedgerOwnerType::ResellerWallet, $reseller->id);

        return $reseller;
    }

    /** @var array<int, string> */
    private array $tokens = [];

    private function tokenFor(Reseller $reseller): string
    {
        return $this->tokens[$reseller->id] ??= AffiliateUser::query()->create([
            'owner_type' => 'reseller', 'owner_id' => $reseller->id,
            'name' => 'Staff', 'email' => 'staff+'.$reseller->id.'@billing.test',
            'password' => Hash::make('secret-password'), 'is_active' => true,
        ])->createToken('affiliate')->plainTextToken;
    }

    private function attempt(Reseller $reseller, string $status, int $amount = 50_000, int $charged = 50_100): WalletTopupAttempt
    {
        return WalletTopupAttempt::query()->create([
            'gateway' => 'chip', 'reseller_id' => $reseller->id, 'reference' => 'WT-'.Str::upper(Str::random(10)),
            'amount_sen' => $amount, 'total_charged_sen' => $charged, 'channel_code' => 'fpx',
            'status' => $status, 'gateway_fee_sen' => 350, 'chip_payment_ref' => 'chip-secret', 'checkout_url' => 'https://gate.chip-in.asia/secret',
            'expires_at' => now()->addMinutes(30),
        ]);
    }

    private function paid(Reseller $reseller, int $amount = 50_000, int $charged = 50_100): WalletTopupAttempt
    {
        $attempt = $this->attempt($reseller, WalletTopupAttemptStatus::Paid->value, $amount, $charged);
        app(LedgerService::class)->credit(LedgerOwnerType::ResellerWallet, $reseller->id, $amount, 'wallet_topup', 'wallet_topup_attempt', $attempt->id);

        return $attempt;
    }

    private function ended(Reseller $reseller, WalletTopupEndCause $cause): WalletTopupAttempt
    {
        $attempt = $this->attempt($reseller, WalletTopupAttemptStatus::Pending->value);
        app(ResellerWalletService::class)->markEnded($attempt, $cause);

        return $attempt->refresh();
    }

    /** @return array<string, mixed> */
    private function billing(Reseller $reseller, int $page = 1): array
    {
        return $this->withToken($this->tokenFor($reseller))->getJson("/api/reseller-portal/wallet/billing?page={$page}")->assertOk()->json();
    }

    public function test_ending_an_attempt_stores_why_and_a_paid_attempt_is_never_given_a_cause(): void
    {
        $reseller = $this->reseller();

        $this->assertSame('portal_cancel', $this->ended($reseller, WalletTopupEndCause::PortalCancel)->end_cause);
        $this->assertSame('expired', $this->ended($reseller, WalletTopupEndCause::Expired)->end_cause);

        $paid = $this->paid($reseller);
        $this->assertFalse(app(ResellerWalletService::class)->markEnded($paid, WalletTopupEndCause::BankFailed));
        $this->assertNull($paid->refresh()->end_cause);
    }

    public function test_billing_lists_every_attempt_and_manual_credit_but_no_rebate_refund_or_order(): void
    {
        $reseller = $this->reseller();
        $this->paid($reseller);
        $this->ended($reseller, WalletTopupEndCause::BankFailed);
        $this->attempt($reseller, WalletTopupAttemptStatus::Pending->value);
        $manual = app(ResellerWalletService::class)->manualCredit($reseller, 100_000, 'bank transfer', null, 1, 'k1');
        $ledger = app(LedgerService::class);
        $ledger->credit(LedgerOwnerType::ResellerWallet, $reseller->id, 500, 'wallet_rebate');
        $ledger->credit(LedgerOwnerType::ResellerWallet, $reseller->id, 700, 'wallet_refund');
        $ledger->debit(LedgerOwnerType::ResellerWallet, $reseller->id, 900, 'wallet_debit');

        $rows = collect($this->billing($reseller)['data']);

        $this->assertCount(4, $rows);
        $this->assertEqualsCanonicalizing(['paid', 'paid', 'failed', 'pending'], $rows->pluck('status')->all());
        $this->assertContains('PB-M-'.$manual->id, $rows->pluck('receipt_number')->all());
    }

    public function test_a_paid_row_shows_what_the_reseller_bore_and_a_manual_credit_is_a_bank_transfer_with_no_fee(): void
    {
        $reseller = $this->reseller();
        $attempt = $this->paid($reseller, 50_000, 50_100);
        $manual = app(ResellerWalletService::class)->manualCredit($reseller, 100_000, 'bank transfer', null, 1, 'k1');

        $rows = collect($this->billing($reseller)['data'])->keyBy('receipt_number');

        $this->assertSame(['amount_sen' => 50_000, 'fee_sen' => 100, 'total_sen' => 50_100, 'method' => 'Online Banking (FPX)', 'status' => 'paid', 'end_cause' => null],
            collect($rows['PB-'.$attempt->reference])->only(['amount_sen', 'fee_sen', 'total_sen', 'method', 'status', 'end_cause'])->all());
        $this->assertSame(['amount_sen' => 100_000, 'fee_sen' => 0, 'total_sen' => 100_000, 'method' => 'Bank transfer', 'status' => 'paid'],
            collect($rows['PB-M-'.$manual->id])->only(['amount_sen', 'fee_sen', 'total_sen', 'method', 'status'])->all());
    }

    public function test_an_unpaid_row_has_no_fee_total_or_receipt_and_says_why(): void
    {
        $reseller = $this->reseller();
        $this->ended($reseller, WalletTopupEndCause::BankFailed);
        $pending = $this->attempt($reseller, WalletTopupAttemptStatus::Pending->value);

        $rows = collect($this->billing($reseller)['data'])->keyBy('status');

        $this->assertSame(['receipt_number' => null, 'amount_sen' => 50_000, 'fee_sen' => null, 'total_sen' => null, 'end_cause' => 'bank_failed'],
            collect($rows['failed'])->only(['receipt_number', 'amount_sen', 'fee_sen', 'total_sen', 'end_cause'])->all());
        $this->assertSame($pending->expires_at->toISOString(), $rows['pending']['expires_at']);
    }

    public function test_every_listed_receipt_downloads(): void
    {
        $reseller = $this->reseller();
        $this->paid($reseller);
        app(ResellerWalletService::class)->manualCredit($reseller, 100_000, 'bank transfer', null, 1, 'k1');
        $this->ended($reseller, WalletTopupEndCause::Expired);
        $token = $this->tokenFor($reseller);

        $numbers = collect($this->withToken($token)->getJson('/api/reseller-portal/wallet/billing')->assertOk()->json('data'))->pluck('receipt_number')->filter();

        $this->assertCount(2, $numbers);
        foreach ($numbers as $number) {
            $this->withToken($token)->get("/api/reseller-portal/wallet/receipts/{$number}")->assertOk();
        }
    }

    public function test_billing_is_newest_first_across_both_sources_and_paged_by_twenty(): void
    {
        $reseller = $this->reseller();
        $this->travelTo(now()->subDays(3));
        $oldest = $this->paid($reseller);
        $this->travelBack();
        $this->travelTo(now()->subDays(2));
        $manual = app(ResellerWalletService::class)->manualCredit($reseller, 100_000, 'bank transfer', null, 1, 'k1');
        $this->travelBack();
        $this->travelTo(now()->subDay());
        $newest = $this->paid($reseller);
        $this->travelBack();

        $this->assertSame(['PB-'.$newest->reference, 'PB-M-'.$manual->id, 'PB-'.$oldest->reference],
            collect($this->billing($reseller)['data'])->pluck('receipt_number')->all());

        foreach (range(1, 20) as $i) {
            $this->attempt($reseller, WalletTopupAttemptStatus::Expired->value);
        }
        $first = $this->billing($reseller);
        $this->assertSame([20, 23, 2], [count($first['data']), $first['total'], $first['last_page']]);
        $this->assertCount(3, $this->billing($reseller, 2)['data']);
    }

    public function test_billing_shows_only_the_callers_own_rows_and_never_platform_payment_details(): void
    {
        $mine = $this->reseller('Mine');
        $other = $this->reseller('Other');
        $this->paid($mine);
        $this->paid($other);

        $rows = $this->billing($mine)['data'];

        $this->assertCount(1, $rows);
        foreach (['gateway_fee_sen', 'chip_payment_ref', 'checkout_url', 'reseller_id'] as $private) {
            $this->assertArrayNotHasKey($private, $rows[0]);
        }
        $this->assertStringNotContainsString('chip-secret', json_encode($rows));
    }

    public function test_an_affiliate_account_has_no_billing(): void
    {
        $affiliate = Affiliate::query()->create(['business_name' => 'Aff', 'slug' => 'aff-'.Str::random(5), 'is_active' => true]);
        $token = AffiliateUser::query()->create([
            'owner_type' => 'affiliate', 'owner_id' => $affiliate->id, 'name' => 'A', 'email' => 'a@billing.test',
            'password' => Hash::make('secret-password'), 'is_active' => true,
        ])->createToken('affiliate')->plainTextToken;

        $this->withToken($token)->getJson('/api/reseller-portal/wallet/billing')->assertForbidden();
    }
}
