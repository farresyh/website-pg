<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Order;
use App\Models\PlatformSettings;
use App\Services\Payment\Charge;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CheckoutControllerFixtures;
use Tests\TestCase;

/** This file: preview-totals matches the real charge. */
class CheckoutControllerPreviewTotalsTest extends TestCase
{
    use CheckoutControllerFixtures;
    use RefreshDatabase;

    /**
     * Bug fix, 2026-08-30 — CheckoutController::previewTotal(). The
     * storefront's pre-payment total never included the transaction
     * fee before this; these tests lock the new preview endpoint's
     * numbers directly against the real /api/checkout charge for the
     * same inputs, so the two can never quietly drift apart again.
     */
    public function test_preview_totals_matches_a_standard_order_with_no_voucher_or_member(): void
    {
        $this->bindGateway();
        ['game' => $game, 'package' => $package] = $this->gameAndPackage(); // selling_price = 500, flat_fee_minor = 210

        $preview = $this->postJson('/api/checkout/preview-totals', [
            'game_id' => $game->id,
            'package_id' => $package->id,
            'channel_code' => 'FPX_ABMB',
        ]);

        $preview->assertOk();
        $preview->assertExactJson(self::withMoney([
            'selling_price_sen' => 500,
            'promo_discount_sen' => 0,
            'member_discount_percent' => null,
            'voucher_discount_sen' => 0,
            'transaction_fee_sen' => 210,
            'final_amount_sen' => 710,
            'night_market_saving_sen' => 0,
            'fee_base_sen' => 500,
            'channel_allowed' => true,
        ]));

        // Parity check against the real charge for the identical inputs.
        $this->postJson('/api/checkout', $this->payload($game, $package))->assertCreated();
        $order = Order::query()->firstOrFail();
        $this->assertSame(710, $order->final_amount);
    }

    public function test_preview_totals_reflects_a_partial_cover_voucher_same_as_the_real_charge(): void
    {
        $this->bindGateway();
        ['game' => $game, 'package' => $package] = $this->gameAndPackage(); // selling_price = 500
        $voucher = $this->voucher(['remaining' => 200]);

        $preview = $this->postJson('/api/checkout/preview-totals', [
            'game_id' => $game->id,
            'package_id' => $package->id,
            'channel_code' => 'FPX_ABMB',
            'voucher_code' => $voucher->code,
            'customer_email' => 'buyer@example.com',
        ]);

        $preview->assertOk();
        // feeBase = 500 - 200 = 300; flat_fee_minor = 210 -> matches
        // test_partial_cover_voucher_reduces_fee_base_and_redeems_after_gateway_success()'s real-order numbers exactly.
        $preview->assertExactJson(self::withMoney([
            'selling_price_sen' => 500,
            'promo_discount_sen' => 0,
            'member_discount_percent' => null,
            'voucher_discount_sen' => 200,
            'transaction_fee_sen' => 210,
            'final_amount_sen' => 510,
            'night_market_saving_sen' => 0,
            'fee_base_sen' => 300,
            'channel_allowed' => true,
        ]));
    }

    public function test_preview_totals_reflects_a_full_cover_voucher_skipping_the_flat_fee(): void
    {
        $this->bindGateway();
        ['game' => $game, 'package' => $package] = $this->gameAndPackage(); // selling_price = 500
        $voucher = $this->voucher(['remaining' => 1000]);

        $preview = $this->postJson('/api/checkout/preview-totals', [
            'game_id' => $game->id,
            'package_id' => $package->id,
            'channel_code' => 'FPX_ABMB',
            'voucher_code' => $voucher->code,
            'customer_email' => 'buyer@example.com',
        ]);

        $preview->assertOk();
        // ADR-024 decision #5: feeBase 0 -> transaction_fee/final_amount forced to 0, not the flat_fee_minor=210.
        $preview->assertExactJson(self::withMoney([
            'selling_price_sen' => 500,
            'promo_discount_sen' => 0,
            'member_discount_percent' => null,
            'voucher_discount_sen' => 500,
            'transaction_fee_sen' => 0,
            'final_amount_sen' => 0,
            'night_market_saving_sen' => 0,
            'fee_base_sen' => 0,
            'channel_allowed' => true,
        ], fpxFeeSen: 0));
    }

    public function test_preview_totals_uses_the_authenticated_members_own_price(): void
    {
        $this->bindGateway();
        ['game' => $game, 'package' => $package] = $this->memberPackage(); // cost 1000, standard 1200, Tier 2 -> member price 1040
        PlatformSettings::current()->update(['membership_enabled' => true]);
        $plan = MembershipPlan::query()->where('name', 'Tier 2')->firstOrFail();
        Membership::query()->create([
            'affiliate_id' => $this->primaryAffiliate()->id,
            'email' => 'member@example.com',
            'membership_plan_id' => $plan->id,
            'status' => 'active',
            'cycle_started_at' => now(),
            'quota_remaining_minor' => 5000,
            'expires_at' => now()->addDays(20),
        ]);
        $token = $this->membershipToken('member@example.com');

        $preview = $this->postJson(
            '/api/checkout/preview-totals',
            ['game_id' => $game->id, 'package_id' => $package->id, 'channel_code' => 'FPX_ABMB'],
            ['Authorization' => "Bearer {$token}"],
        );

        $preview->assertOk();
        $preview->assertExactJson(self::withMoney([
            'selling_price_sen' => 1040,
            'promo_discount_sen' => 0,
            'member_discount_percent' => 80.0,
            'voucher_discount_sen' => 0,
            'transaction_fee_sen' => 210,
            'final_amount_sen' => 1250,
            'night_market_saving_sen' => 0,
            'fee_base_sen' => 1040,
            'channel_allowed' => true,
        ]));
    }

    public function test_preview_totals_rejects_an_inactive_package(): void
    {
        $this->activeChannel();
        ['game' => $game, 'package' => $package] = $this->gameAndPackage([], ['is_active' => false]);

        $this->postJson('/api/checkout/preview-totals', [
            'game_id' => $game->id,
            'package_id' => $package->id,
            'channel_code' => 'FPX_ABMB',
        ])->assertStatus(422);
    }

    /** ADR-022 2026-12-11 PayLater addendum, decision 9: with no method chosen, the preview has no fee and gives the fee base. */
    public function test_preview_totals_without_a_channel_gives_the_fee_base_and_no_fee(): void
    {
        $this->bindGateway();
        ['game' => $game, 'package' => $package] = $this->gameAndPackage(); // selling_price = 500

        $this->postJson('/api/checkout/preview-totals', ['game_id' => $game->id, 'package_id' => $package->id])
            ->assertOk()
            ->assertJsonPath('fee_base_money.minor', 500)->assertJsonPath('transaction_fee_money.minor', 0)->assertJsonPath('final_amount_money.minor', 500)->assertJsonPath('channel_allowed', true);
    }

    /** Decisions 7–9: a method whose minimum the fee base misses is priced without its fee and reported as not allowed. */
    public function test_preview_totals_reports_a_method_below_its_minimum_without_erroring(): void
    {
        $this->bindGateway();
        $this->activeChannel('PAYLATER', ['category' => 'paylater', 'percentage_rate' => 6.5, 'flat_fee_minor' => 0, 'min_order_minor' => 2000]);
        ['game' => $game, 'package' => $package] = $this->gameAndPackage(); // selling_price = 500

        $this->postJson('/api/checkout/preview-totals', ['game_id' => $game->id, 'package_id' => $package->id, 'channel_code' => 'PAYLATER'])
            ->assertOk()
            ->assertJsonPath('fee_base_money.minor', 500)->assertJsonPath('transaction_fee_money.minor', 0)->assertJsonPath('final_amount_money.minor', 500)->assertJsonPath('channel_allowed', false);
    }

    /** Decisions 7–8: checkout refuses a charge below the method's minimum, before any order exists. */
    public function test_checkout_refuses_a_method_below_its_minimum_and_creates_nothing(): void
    {
        $this->bindGateway();
        $this->activeChannel('PAYLATER', ['category' => 'paylater', 'percentage_rate' => 6.5, 'flat_fee_minor' => 0, 'min_order_minor' => 2000]);
        ['game' => $game, 'package' => $package] = $this->gameAndPackage(); // selling_price = 500

        $this->postJson('/api/checkout', $this->payload($game, $package, ['channel_code' => 'PAYLATER']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.channel_code.0', 'This payment method needs at least RM20.00 after discounts. Please choose another method.');
        $this->assertSame(0, Order::query()->count());
    }

    /** Decision 7: a full voucher cover never reaches a gateway, so a method's minimum never refuses it. */
    public function test_a_full_voucher_cover_passes_a_methods_minimum(): void
    {
        $this->bindGateway();
        $this->activeChannel('PAYLATER', ['category' => 'paylater', 'percentage_rate' => 6.5, 'flat_fee_minor' => 0, 'min_order_minor' => 2000]);
        ['game' => $game, 'package' => $package] = $this->gameAndPackage(); // selling_price = 500
        $this->voucher(['remaining' => 1000]);
        Queue::fake();

        $this->postJson('/api/checkout', $this->payload($game, $package, ['channel_code' => 'PAYLATER', 'voucher_code' => 'KRS-CHECKOUT-TEST']))->assertCreated();
        $this->assertSame(0, Order::query()->firstOrFail()->final_amount);
    }

    /**
     * ADR-154 2026-12-14 4c addendum, decision 2 (PRD §16 item 226): each `*_sen`
     * amount written here is in the response only as a MYR money object.
     *
     * @param  array<string, mixed>  $sen
     * @return array<string, mixed>
     */
    /** Every preview also names each method's fit and fee (ADR-154 PR 7b addendum, point 14); FPX_ABMB here. */
    private static function withMoney(array $sen, ?int $fpxFeeSen = 210): array
    {
        $sen['methods'] = [['channel_code' => 'FPX_ABMB', 'fits' => $fpxFeeSen !== null, 'transaction_fee_money' => $fpxFeeSen === null ? null : Money::json(Charge::myr($fpxFeeSen))]];
        foreach ($sen as $key => $value) {
            if (str_ends_with($key, '_sen')) {
                $sen[substr($key, 0, -4).'_money'] = Money::json(Charge::myr($value));
                unset($sen[$key]);
            }
        }

        return $sen;
    }
}
