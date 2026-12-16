<?php

namespace App\Services\Membership;

use App\Models\Affiliate;
use App\Models\Game;
use App\Models\MembershipPlan;
use App\Models\Order;
use App\Models\Package;
use App\Models\PlatformSettings;
use App\Services\NightMarket\NightMarketWeek;
use App\Services\Order\PaymentStatus;
use App\Services\Payment\Charge;
use App\Services\Pricing\MembershipPricingService;
use App\Services\Pricing\PricingBasis;
use App\Services\Region\Region;
use App\Services\Region\RegionalProduct;
use App\Services\Region\RegionPrice;
use App\Support\Money;

/**
 * ADR-055 2026-12-08 addendum (PRD §16 item 150): Membership and Night
 * Market shown to a buyer who paid the Standard price. The one place that
 * decides who is eligible and what they would have saved; the order status
 * page, the payment receipt email and the WhatsApp delivered receipt all
 * read it. Only the saving is shown, never cost or margin.
 *
 * A foreign order (ADR-154 2026-12-16 PR 7 addendum, point 9) is judged on
 * the order itself: the plans priced in its currency, the quota at its own
 * quote, the threshold in MYR; the amounts are shown in its currency
 * (`*_money`). Night Market is Malaysia's.
 */
final class BuyerPromo
{
    public function __construct(private readonly MembershipPricingService $pricing) {}

    /**
     * @return array{
     *     membership: array{plan_name: string, fee_from_sen: int, member_price_sen: ?int, saving_sen: ?int, typical_saving_percent: ?float, fee_from_money: array<string, int|string>, member_price_money: ?array<string, int|string>, saving_money: ?array<string, int|string>}|null,
     *     night_market: array{open: bool, opens_at: ?string}|null,
     * }|null
     */
    public function forOrder(Order $order): ?array
    {
        $settings = PlatformSettings::current();

        if (! $settings->buyer_promo_enabled
            || $order->pricing_basis !== PricingBasis::Standard
            || $order->wallet_reseller_id !== null
            || $order->is_test
            || $order->payment_status !== PaymentStatus::Paid) {
            return null;
        }

        $region = Region::from($order->region ?? Region::MY->value);

        // Brand, game and package are read fresh: callers eager-load them
        // with a few columns only (`affiliate:id,is_owned`, `game:id,name`),
        // which would read a switch or the markup as missing.
        $brand = Affiliate::query()->find($order->affiliate_id);
        $game = $order->game_id === null ? null : Game::query()->find($order->game_id);
        $membership = $brand !== null && $brand->membershipEnabledEffective($settings) && $game?->memberPricingApplies()
            ? $this->membership($order, (int) $settings->buyer_promo_min_saving_sen)
            : null;
        // ADR-154 PR 5 addendum, point 12: Night Market is Malaysia's.
        $nightMarket = $brand !== null && $brand->nightMarketEnabledEffective($settings) && $region->sells(RegionalProduct::NightMarket) ? $this->nightMarket() : null;

        return $membership === null && $nightMarket === null ? null : ['membership' => $membership, 'night_market' => $nightMarket];
    }

    /**
     * One line for a receipt: this order's saving when it clears the
     * threshold, else Night Market, else the typical saving. A short title,
     * the sentence and the link apart: the email sets them as a panel that
     * names the brand's domain; WhatsApp puts each on its own line.
     *
     * @return array{title: string, text: string, url: string}|null
     */
    public function receiptLine(Order $order, string $origin): ?array
    {
        $promo = $this->forOrder($order);

        if ($promo === null) {
            return null;
        }

        $origin = rtrim($origin, '/');
        $member = $promo['membership'];
        // The membership page of the region the order was bought in (2026-12-16 PR 7 addendum, point 10).
        $membershipUrl = $origin.Region::from($order->region ?? Region::MY->value)->path().'/membership';

        if ($member !== null && $member['saving_money'] !== null) {
            return ['title' => 'Membership', 'text' => "A {$member['plan_name']} member pays {$member['member_price_money']['display']} for this order, saving {$member['saving_money']['display']}.", 'url' => $membershipUrl];
        }

        if ($promo['night_market'] !== null) {
            return ['title' => 'Night Market', 'text' => 'Discount cards picked for you, every Friday 8pm to Sunday.', 'url' => "{$origin}/night-market"];
        }

        if ($member !== null && $member['typical_saving_percent'] !== null) {
            return ['title' => 'Membership', 'text' => "Members save about {$member['typical_saving_percent']}% on a typical top-up.", 'url' => $membershipUrl];
        }

        return null;
    }

    /** @return array<string, mixed>|null the shape `forOrder()` documents */
    private function membership(Order $order, int $minSavingSen): ?array
    {
        $currency = $order->currency ?? Region::MY->currency();
        $plans = MembershipPlan::pricedIn($currency);

        if ($plans->isEmpty()) {
            return null;
        }

        // ADR-055 decision 2: the top tier, by discount, never by name.
        $top = $plans->sortByDesc(fn (MembershipPlan $plan) => (float) $plan->discount_percent)->first();
        $discount = (float) $top->discount_percent;
        $price = RegionPrice::ofOrder($order);

        // Checkout prices a member from the package's own markup (combo
        // included); a Standard order keeps no markup snapshot of its own.
        $markup = $order->markup_percent ?? Package::query()->whereKey($order->package_id)->value('markup_percent');
        $saving = null;
        $memberPriceSen = null;

        if ($markup !== null) {
            // What the buyer actually paid for the package: a promo is never on top of member pricing (ADR-118 R13).
            $paidSen = $order->selling_price - (int) $order->promo_discount_sen;
            $quote = $this->pricing->priceWithinQuota(
                $paidSen,
                $this->pricing->calculateMemberPrice($order->cost_price, (float) $markup, $discount),
                (int) $price->planQuotaInMyr($top),
            );

            if ($quote !== null && $paidSen - $quote['price_sen'] >= max(1, $minSavingSen)) {
                $memberPriceSen = $quote['price_sen'];
                $saving = $paidSen - $quote['price_sen'];
            }
        }

        $typical = $saving === null ? $this->typicalSavingPercent($discount) : null;

        if ($saving === null && $typical === null) {
            return null;
        }

        // Shown in the order's currency: the member price at the order's own
        // quote, the saving against what this order charged for the package.
        $charged = $order->chargeMoney();
        $memberLocal = $memberPriceSen === null ? null : $price->convert($memberPriceSen);
        $savingLocal = $memberLocal === null ? null : $charged['selling']->minor - $charged['promo']->minor - $memberLocal;
        if ($savingLocal !== null && $savingLocal <= 0) {
            [$memberPriceSen, $saving, $memberLocal, $savingLocal] = [null, null, null, null];
            $typical = $this->typicalSavingPercent($discount);
            if ($typical === null) {
                return null;
            }
        }

        return [
            'plan_name' => $top->name,
            'fee_from_sen' => (int) $plans->min('fee_sen'),
            'member_price_sen' => $memberPriceSen,
            'saving_sen' => $saving,
            'typical_saving_percent' => $typical,
            'fee_from_money' => Money::json(new Charge($currency, (int) $plans->min(fn (MembershipPlan $plan) => $plan->priceIn($currency)['fee_minor']))),
            'member_price_money' => $memberLocal === null ? null : Money::json(new Charge($currency, $memberLocal)),
            'saving_money' => $savingLocal === null ? null : Money::json(new Charge($currency, $savingLocal)),
        ];
    }

    /** The median package's saving (the /membership page's own figure), so "about", never "up to". */
    private function typicalSavingPercent(float $discount): ?float
    {
        $percent = once(function () use ($discount) {
            $package = $this->pricing->representativePackage();

            return $package === null ? 0.0 : $this->pricing->realSavingsPercent($package, $discount);
        });

        return $percent > 0 ? $percent : null;
    }

    /** @return array{open: bool, opens_at: ?string} */
    private function nightMarket(): array
    {
        $open = NightMarketWeek::openKey(now()) !== null;

        return ['open' => $open, 'opens_at' => $open ? null : NightMarketWeek::opensAt(now())->toISOString()];
    }
}
