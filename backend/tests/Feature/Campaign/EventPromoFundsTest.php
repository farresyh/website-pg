<?php

namespace Tests\Feature\Campaign;

use App\Models\Affiliate;
use App\Models\Campaign;
use App\Models\EventPromo;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\PromoCodeRedemption;
use App\Models\Withdrawal;
use App\Services\Affiliate\AffiliateFunds;
use App\Services\Affiliate\AffiliateTierFeeService;
use App\Services\Affiliate\AffiliateWithdrawalService;
use App\Services\Campaign\CampaignService;
use App\Services\Campaign\EventPromoService;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\Support\EventPromoFixtures;
use Tests\Support\OrderFulfillmentFixtures;
use Tests\TestCase;

/**
 * ADR-158 decisions 9–14 and its worked example: RM300 in the balance, a
 * RM30 budget, an order that takes RM4.06 off the RM4.56 the affiliate earns.
 */
class EventPromoFundsTest extends TestCase
{
    use EventPromoFixtures;
    use OrderFulfillmentFixtures;
    use RefreshDatabase;

    private Affiliate $brand;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 04:00:00');
        $this->primaryAffiliate();
        $this->brand = $this->affiliateWithBalance(30_000);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function held(): int
    {
        return app(AffiliateFunds::class)->heldSen($this->brand->id);
    }

    private function available(): int
    {
        return app(AffiliateFunds::class)->availableSen($this->brand->id);
    }

    private function balance(): int
    {
        return app(LedgerService::class)->balance(LedgerOwnerType::Affiliate, $this->brand->id);
    }

    /** RM81.16, RM4.06 off: the affiliate earns RM0.50. */
    private function promoOrder(EventPromo $promo, string $number = 'PG-ONE'): Order
    {
        $order = $this->paidOrder([
            'order_number' => $number, 'affiliate_id' => $this->brand->id, 'selling_price' => 7710, 'cost_price' => 7300,
            'platform_profit' => 360, 'affiliate_profit' => 50, 'promo_code_id' => $promo->code->id, 'promo_discount_sen' => 406,
        ]);
        PromoCodeRedemption::query()->create(['promo_code_id' => $promo->code->id, 'order_id' => $order->id, 'amount_sen' => 406, 'status' => 'reserved']);

        return $order;
    }

    private function assertInvalid(string $field, Closure $action): void
    {
        try {
            $action();
            $this->fail("Expected a refusal on {$field}.");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }
    }

    public function test_the_worked_example_a_delivered_order(): void
    {
        $promo = $this->eventPromo($this->brand);
        $this->assertSame([3000, 27_000, 30_000], [$this->held(), $this->available(), $this->balance()], 'held, not debited');

        $order = $this->promoOrder($promo);
        $this->assertSame([3000, 27_000], [$this->held(), $this->available()], 'a checkout moves nothing');

        $this->service($this->fakeSupplierAdapter(true, ['supplier_ref' => 'S1']))->fulfill($order);

        $this->assertSame(30_050, $this->balance());
        $this->assertSame(3000 - 406, $this->held());
    }

    public function test_the_worked_example_a_failed_order_gives_the_budget_back(): void
    {
        $promo = $this->eventPromo($this->brand);
        $order = $this->promoOrder($promo);

        app(CampaignService::class)->restore($order->id);

        $this->assertSame([3000, 30_000], [$this->held(), $this->balance()]);
    }

    public function test_a_partial_delivery_takes_the_part_it_kept(): void
    {
        $promo = $this->eventPromo($this->brand);
        app(CampaignService::class)->restore($this->promoOrder($promo)->id, 100);

        $this->assertSame(3000 - 306, $this->held());
    }

    public function test_a_late_failure_puts_the_discount_back_in_the_hold(): void
    {
        $promo = $this->eventPromo($this->brand);
        $order = $this->promoOrder($promo);
        app(CampaignService::class)->commit($order->id);
        $this->assertSame(2594, $this->held());

        app(CampaignService::class)->reopen($order->id);

        $this->assertSame(3000, $this->held());
    }

    public function test_an_ended_promo_holds_only_what_unpaid_orders_may_still_take(): void
    {
        $promo = $this->eventPromo($this->brand);
        $delivered = $this->promoOrder($promo);
        $this->promoOrder($promo, 'PG-TWO');
        app(CampaignService::class)->commit($delivered->id);

        app(EventPromoService::class)->end($promo);

        $this->assertSame(406, $this->held());
    }

    public function test_a_promo_past_its_end_date_lets_go_by_itself(): void
    {
        $this->eventPromo($this->brand);
        Carbon::setTestNow(now()->addDays(6));

        $this->assertSame(0, $this->held());
    }

    public function test_a_budget_above_what_is_available_is_refused_and_leaves_nothing_behind(): void
    {
        $this->eventPromo($this->brand, ['budget_sen' => 20_000]);

        $this->assertInvalid('budget_sen', fn () => $this->eventPromo($this->brand, ['code' => 'PAYDAY', 'budget_sen' => 10_001]));
        $this->assertSame(1, EventPromo::query()->count());

        $this->eventPromo($this->brand, ['code' => 'PAYDAY', 'budget_sen' => 10_000]);
        $this->assertSame(0, $this->available());
    }

    public function test_open_tickets_and_the_fee_due_before_the_payout_are_not_available(): void
    {
        Withdrawal::query()->create(['owner_type' => 'affiliate', 'owner_id' => $this->brand->id, 'payout_period' => '2026-12', 'amount' => 12_000, 'status' => 'pending', 'bank_name' => 'M', 'bank_account_no' => '1', 'bank_account_holder' => 'A']);
        $this->assertSame(18_000, $this->available());

        $this->brand->subscription->update(['next_charge_at' => '2026-12-20 00:00:00']);
        $this->assertSame(13_000, $this->available());
    }

    public function test_raising_a_budget_asks_for_the_difference_only(): void
    {
        $promo = $this->eventPromo($this->brand, ['budget_sen' => 20_000]);
        $service = app(EventPromoService::class);

        $this->assertInvalid('budget_sen', fn () => $service->update($promo, ['budget_sen' => 30_001]));
        $this->assertSame(20_000, $this->held());

        $service->update($promo, ['budget_sen' => 30_000]);
        $this->assertSame(0, $this->available());
    }

    public function test_an_edit_that_holds_no_more_passes_even_when_the_balance_has_fallen(): void
    {
        $promo = $this->eventPromo($this->brand, ['budget_sen' => 30_000]);
        app(LedgerService::class)->clawback(LedgerOwnerType::Affiliate, $this->brand->id, 5000, 'adjustment');
        $this->assertSame(-5000, $this->available());

        app(EventPromoService::class)->update($promo, ['name' => 'Xmas', 'budget_sen' => 29_000]);

        $this->assertSame('Xmas', $promo->fresh()->name);
    }

    public function test_the_percentage_is_fixed_once_used_and_a_closed_promo_never_opens_again(): void
    {
        $promo = $this->eventPromo($this->brand);
        $service = app(EventPromoService::class);
        $service->update($promo, ['discount_percent' => 6]);
        $this->promoOrder($promo);
        $this->assertInvalid('discount_percent', fn () => $service->update($promo, ['discount_percent' => 7]));

        $service->end($promo);
        $this->assertInvalid('promo', fn () => $service->update($promo, ['ends_at' => now()->addMonth()->toIso8601String()]));
    }

    public function test_an_affiliates_promo_needs_the_agreement_and_a_sane_window(): void
    {
        $this->assertInvalid('agreement_note', fn () => $this->eventPromo($this->brand, ['agreement_note' => ' ']));
        $this->assertInvalid('ends_at', fn () => $this->eventPromo($this->brand, ['ends_at' => now()->subHour()->toIso8601String()]));
    }

    public function test_the_payer_is_frozen_when_the_promo_is_made(): void
    {
        $promo = $this->eventPromo($this->brand);
        $this->brand->forceFill(['is_owned' => true])->save();

        $this->assertSame(Campaign::FUNDED_BY_AFFILIATE, $promo->fresh()->funded_by);
        $this->assertSame(3000, $this->held());

        $owned = $this->eventPromo(Affiliate::primary(), ['code' => 'OURS', 'agreement_note' => null]);
        $this->assertSame(Campaign::FUNDED_BY_PLATFORM, $owned->funded_by);
        $this->assertSame(0, app(AffiliateFunds::class)->heldSen(Affiliate::primary()->id));
    }

    public function test_the_monthly_payout_leaves_the_held_money_and_says_so(): void
    {
        $this->eventPromo($this->brand, ['ends_at' => '2027-01-05 00:00:00']);
        Carbon::setTestNow('2027-01-01 02:00:00');
        $payouts = app(AffiliateWithdrawalService::class);

        $plan = $payouts->plan($this->brand);
        // Fee 50.00 falls on 9 January, held 30.00.
        $this->assertSame([30_000, 5000, 3000, 22_000], [$plan['balance'], $plan['reserve'], $plan['held'], $plan['amount']]);
        $this->assertSame(22_000, $payouts->openMonthly($this->brand)->amount);
        $this->assertSame(0, $this->available());
    }

    public function test_a_tier_fee_ignores_the_hold(): void
    {
        $this->eventPromo($this->brand, ['budget_sen' => 30_000]);

        app(AffiliateTierFeeService::class)->chargeCycle($this->brand->subscription);

        $this->assertSame(25_000, $this->balance());
        $this->assertSame(1, LedgerEntry::query()->where('type', 'affiliate_tier_fee')->count());
    }
}
