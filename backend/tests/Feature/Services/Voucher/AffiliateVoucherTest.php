<?php

namespace Tests\Feature\Services\Voucher;

use App\Models\AdminUser;
use App\Models\Affiliate;
use App\Models\BudgetEnvelopePosting;
use App\Models\Campaign;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\Voucher;
use App\Services\Accounting\CashPositionService;
use App\Services\Accounting\MonthlyAccountingSummaryService;
use App\Services\Accounting\TransactionRegisterService;
use App\Services\Affiliate\AffiliateFunds;
use App\Services\Affiliate\AffiliateStatementService;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Services\Voucher\InvalidVoucherException;
use App\Services\Voucher\VoucherCosts;
use App\Services\Voucher\VoucherService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\EventPromoFixtures;
use Tests\TestCase;

/**
 * ADR-158 decisions 16 to 18, 20 and 29: a voucher on an affiliate's brand is
 * paid from that affiliate's balance at issue; the unspent part comes back
 * there once, and no book of ours moves but the claim itself.
 */
class AffiliateVoucherTest extends TestCase
{
    use EventPromoFixtures;
    use RefreshDatabase;

    private AdminUser $admin;

    private Affiliate $brand;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::create(2026, 12, 10, 12, 0, 0, 'Asia/Kuala_Lumpur'));
        $this->admin = AdminUser::factory()->superAdmin()->create();
        $this->brand = $this->affiliateWithBalance(30_000, feeSen: 0);
    }

    /** @param  array<string, mixed>  $overrides */
    private function issue(array $overrides = []): Voucher
    {
        return app(VoucherService::class)->issue(...[
            'customerEmail' => 'buyer@example.com', 'amount' => 3_000, 'reason' => 'Loyal customer', 'expiresAt' => '2026-12-20',
            'createdBy' => $this->admin->id, 'approvedBy' => null, 'affiliateId' => $this->brand->id, 'agreementNote' => 'Agreed on WhatsApp',
            ...$overrides,
        ]);
    }

    private function balance(): int
    {
        return app(LedgerService::class)->balance(LedgerOwnerType::Affiliate, $this->brand->id);
    }

    private function claims(int $month = 12, int $year = 2026): array
    {
        $claims = app(CashPositionService::class)->asOf($year, $month, 0)['claims'];

        return [$claims['affiliate_earnings_sen'], $claims['vouchers_outstanding_sen']];
    }

    private function spend(Voucher $voucher, int $sen): Order
    {
        $order = Order::factory()->create(['affiliate_id' => $this->brand->id]);
        app(VoucherService::class)->redeem($voucher->id, $order->id, $sen, 'buyer@example.com', null, $this->brand->id);

        return $order;
    }

    public function test_its_face_leaves_the_affiliates_balance_and_nothing_of_ours(): void
    {
        $profit = app(MonthlyAccountingSummaryService::class)->forPeriod(2026, 12);
        $voucher = $this->issue();

        $this->assertSame($this->brand->id, $voucher->charged_affiliate_id);
        $this->assertSame('Agreed on WhatsApp', $voucher->agreement_note);
        $this->assertFalse($voucher->isMarketing());
        $this->assertSame(27_000, $this->balance());
        $this->assertSame(27_000, app(AffiliateFunds::class)->availableSen($this->brand->id));

        $row = LedgerEntry::query()->where('type', 'voucher_issued')->sole();
        $this->assertSame([LedgerOwnerType::Affiliate->value, -3_000], [$row->owner_type, $row->amount]);
        $this->assertStringNotContainsString('buyer@example.com', $row->reason);
        $this->assertSame(0, BudgetEnvelopePosting::query()->count());
        $this->assertSame($profit, app(MonthlyAccountingSummaryService::class)->forPeriod(2026, 12));
        $this->assertSame([27_000, 3_000], $this->claims());
    }

    public function test_it_is_refused_above_what_is_available_not_above_the_balance(): void
    {
        $this->eventPromo($this->brand, ['budget_sen' => 28_000]);

        try {
            $this->issue();
            $this->fail('RM20 is free, so RM30 must be refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('RM20.00', $e->errors()['amount'][0]);
        }
        $this->assertSame([0, 30_000], [Voucher::query()->count(), $this->balance()]);

        $this->issue(['amount' => 2_000]);
        $this->assertSame(0, app(AffiliateFunds::class)->availableSen($this->brand->id));
    }

    public function test_it_needs_an_expiry_and_an_agreement_and_no_campaign(): void
    {
        $campaign = Campaign::query()->create(['name' => 'KOL', 'affiliate_id' => $this->primaryAffiliate()->id]);

        try {
            $this->issue(['expiresAt' => null, 'agreementNote' => ' ', 'campaignId' => $campaign->id]);
            $this->fail('It must be refused.');
        } catch (ValidationException $e) {
            $this->assertEqualsCanonicalizing(['expires_at', 'agreement_note', 'campaign_id'], array_keys($e->errors()));
        }
        $this->assertSame(30_000, $this->balance());
    }

    public function test_the_same_submit_twice_takes_the_money_once(): void
    {
        $first = $this->issue(['amount' => 20_000, 'idempotencyKey' => 'same-form-open']);
        $second = $this->issue(['amount' => 20_000, 'idempotencyKey' => 'same-form-open']);

        $this->assertTrue($first->is($second));
        $this->assertSame(10_000, $this->balance());
    }

    public function test_the_payer_is_frozen_at_issue(): void
    {
        $voucher = $this->issue();
        $this->brand->update(['is_owned' => true]);

        app(VoucherService::class)->revoke($voucher, $this->admin->id, 'Wrong customer');
        $this->assertSame(30_000, $this->balance());
    }

    public function test_a_revoke_gives_back_what_was_not_spent(): void
    {
        $voucher = $this->issue();
        app(VoucherService::class)->commit($this->spend($voucher, 1_000)->id);

        app(VoucherService::class)->revoke($voucher, $this->admin->id, 'Wrong customer');
        $this->assertSame(29_000, $this->balance());

        $this->travelTo(Carbon::create(2026, 12, 22, 9, 0, 0, 'Asia/Kuala_Lumpur'));
        $this->assertSame(0, app(VoucherCosts::class)->sweepExpired());
        $this->assertSame([29_000, 0], $this->claims());
        $this->assertSame(0, app(MonthlyAccountingSummaryService::class)->forPeriod(2026, 12)['voucher_breakage_sen']);
    }

    public function test_an_expired_one_is_owed_until_the_sweep_returns_it_once(): void
    {
        $this->issue();
        $this->travelTo(Carbon::create(2026, 12, 21, 0, 5, 0, 'Asia/Kuala_Lumpur'));

        // Expired, not swept: the customer's claim still holds the money, so no gap opens.
        $this->assertSame([27_000, 3_000], $this->claims());

        $this->artisan('app:return-expired-vouchers')->assertSuccessful();
        $this->artisan('app:return-expired-vouchers')->assertSuccessful();

        $this->assertSame([30_000, 0], $this->claims());
        $this->assertSame(1, LedgerEntry::query()->where('type', 'voucher_returned')->count());
        $this->assertSame(0, app(MonthlyAccountingSummaryService::class)->forPeriod(2026, 12)['voucher_breakage_sen']);
    }

    public function test_one_that_expires_at_a_month_end_moves_both_claims_in_the_next_month(): void
    {
        $voucher = $this->issue(['expiresAt' => '2026-12-31']);
        // An order that happens to have the voucher's id: the statement must not name it on the voucher's row.
        $order = Order::factory()->create(['id' => $voucher->id, 'affiliate_id' => $this->brand->id, 'platform_profit' => 0, 'affiliate_profit' => 0]);
        app(LedgerService::class)->creditOrderProfit($order);
        $this->travelTo(Carbon::create(2027, 1, 1, 0, 15, 0, 'Asia/Kuala_Lumpur'));
        app(VoucherCosts::class)->sweepExpired();

        $this->assertSame([27_000, 3_000], $this->claims());
        $this->assertSame([30_000, 0], $this->claims(1, 2027));

        $this->travelTo(Carbon::create(2027, 2, 1, 9, 0, 0, 'Asia/Kuala_Lumpur'));
        // figures() throws when a statement does not tally with the ledger.
        $statements = app(AffiliateStatementService::class);
        $december = $statements->figures($this->brand, '2026-12')['adjustments'];
        $this->assertSame([30_000, -3_000], array_column($december, 'amount_sen'));
        $this->assertSame([null, null], array_column($december, 'order'));
        $this->assertSame([3_000], array_column($statements->figures($this->brand, '2027-01')['adjustments'], 'amount_sen'));
    }

    public function test_a_restore_after_expiry_comes_back_on_its_own_before_or_after_the_sweep(): void
    {
        foreach ([true, false] as $sweptFirst) {
            $voucher = $this->issue();
            $order = $this->spend($voucher, 1_000);
            $this->travelTo(Carbon::create(2026, 12, 21, 0, 5, 0, 'Asia/Kuala_Lumpur'));

            $steps = [fn () => app(VoucherCosts::class)->sweepExpired(), fn () => app(VoucherService::class)->restore($order->id)];
            foreach ($sweptFirst ? $steps : array_reverse($steps) as $step) {
                $step();
                // The two claims hold everything but the RM10 the order still has, in either order.
                $this->travel(2)->seconds();
                $restored = $step === $steps[1] || ! $sweptFirst;
                $this->assertSame($restored ? 30_000 : 29_000, array_sum($this->claims()));
            }

            $this->assertSame([30_000, 0], [$this->balance(), $this->claims()[1]]);
            $this->travelTo(Carbon::create(2026, 12, 10, 12, 0, 0, 'Asia/Kuala_Lumpur'));
        }
    }

    public function test_it_never_merges_and_is_never_paid_out_in_cash(): void
    {
        $a = $this->issue();
        $b = $this->issue();

        $this->assertNotNull($a->cashRefundRefusal());
        $this->expectException(InvalidVoucherException::class);
        $this->expectExceptionMessage('an affiliate paid for');
        app(VoucherService::class)->merge([$a->id, $b->id], 'One code', $this->admin->id, '2026-12-20');
    }

    public function test_the_register_lists_its_issue_and_its_return(): void
    {
        $voucher = $this->issue();
        app(VoucherService::class)->revoke($voucher, $this->admin->id, 'Wrong customer');

        $rows = collect(app(TransactionRegisterService::class)->rows(null, null))->whereIn('type', ['affiliate_voucher_issued', 'affiliate_voucher_returned']);
        $this->assertEqualsCanonicalizing([-3_000, 3_000], $rows->pluck('net_sen')->all());
        $this->assertStringContainsString("Acme — Voucher {$voucher->code}", $rows->first()['description']);
    }

    public function test_the_api_takes_it_from_a_super_admin_only_and_shows_what_is_available(): void
    {
        $body = fn () => [
            'customer_email' => 'buyer@example.com', 'amount' => 3_000, 'reason' => 'Loyal', 'expires_at' => '2026-12-20',
            'idempotency_key' => (string) Str::uuid(), 'affiliate_id' => $this->brand->id, 'agreement_note' => 'WhatsApp',
        ];

        $staff = AdminUser::factory()->create(['role' => 'admin']);
        $this->actingAs($staff, 'sanctum')->postJson('/api/vouchers', $body())->assertUnprocessable()->assertJsonValidationErrors('affiliate_id');
        $this->actingAs($staff, 'sanctum')->getJson("/api/vouchers/affiliates/{$this->brand->id}/available")->assertForbidden();

        $this->actingAs($this->admin, 'sanctum');
        $this->postJson('/api/vouchers', $body())->assertCreated()->assertJsonPath('charged_affiliate_id', $this->brand->id);
        $this->getJson("/api/vouchers/affiliates/{$this->brand->id}/available")->assertOk()->assertExactJson(['available_sen' => 27_000]);
        $this->getJson("/api/vouchers/affiliates/{$this->primaryAffiliate()->id}/available")->assertNotFound();
        $this->postJson('/api/vouchers', ['agreement_note' => null] + $body())->assertUnprocessable()->assertJsonValidationErrors('agreement_note');
    }

    public function test_an_affiliate_with_an_open_voucher_cannot_be_deleted(): void
    {
        $voucher = $this->issue(['amount' => 30_000]);
        $this->assertSame(0, $this->balance());

        $this->actingAs($this->admin, 'sanctum');
        $this->deleteJson("/api/affiliates/{$this->brand->id}")->assertUnprocessable()->assertJsonPath('errors.affiliate.0', fn (string $m) => str_contains($m, 'voucher this affiliate paid for'));

        app(VoucherService::class)->commit($this->spend($voucher, 30_000)->id);
        $this->deleteJson("/api/affiliates/{$this->brand->id}")->assertSuccessful();
    }
}
