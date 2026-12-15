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
use App\Services\Pricing\MembershipPricingService;
use App\Services\Pricing\PricingBasis;

/**
 * ADR-055 2026-12-08 addendum (PRD §16 item 150): Membership and Night
 * Market shown to a buyer who paid the Standard price. The one place that
 * decides who is eligible and what they would have saved; the order status
 * page, the payment receipt email and the WhatsApp delivered receipt all
 * read it. Only the saving is shown, never cost or margin.
 */
final class BuyerPromo
{
    public function __construct(private readonly MembershipPricingService $pricing) {}

    /**
     * @return array{
     *     membership: array{plan_name: string, fee_from_sen: int, member_price_sen: ?int, saving_sen: ?int, typical_saving_percent: ?float}|null,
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

        // Brand, game and package are read fresh: callers eager-load them
        // with a few columns only (`affiliate:id,is_owned`, `game:id,name`),
        // which would read a switch or the markup as missing.
        $brand = Affiliate::query()->find($order->affiliate_id);
        $game = $order->game_id === null ? null : Game::query()->find($order->game_id);
        $membership = $brand !== null && $brand->membershipEnabledEffective($settings) && $game?->memberPricingApplies()
            ? $this->membership($order, (int) $settings->buyer_promo_min_saving_sen)
            : null;
        $nightMarket = $brand !== null && $brand->nightMarketEnabledEffective($settings) ? $this->nightMarket() : null;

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

        if ($member !== null && $member['saving_sen'] !== null) {
            return ['title' => 'Membership', 'text' => "A {$member['plan_name']} member pays ".self::rm($member['member_price_sen']).' for this order, saving '.self::rm($member['saving_sen']).'.', 'url' => "{$origin}/membership"];
        }

        if ($promo['night_market'] !== null) {
            return ['title' => 'Night Market', 'text' => 'Discount cards picked for you, every Friday 8pm to Sunday.', 'url' => "{$origin}/night-market"];
        }

        if ($member !== null && $member['typical_saving_percent'] !== null) {
            return ['title' => 'Membership', 'text' => "Members save about {$member['typical_saving_percent']}% on a typical top-up.", 'url' => "{$origin}/membership"];
        }

        return null;
    }

    /** @return array{plan_name: string, fee_from_sen: int, member_price_sen: ?int, saving_sen: ?int, typical_saving_percent: ?float}|null */
    private function membership(Order $order, int $minSavingSen): ?array
    {
        // ADR-154 2026-12-15 PR 5 addendum (5c): a foreign order's saving would be
        // MYR against a local membership; the promo is Malaysia's until PR 7 prices it.
        if ($order->currency !== null && $order->currency !== 'MYR') {
            return null;
        }

        $plans = once(fn () => MembershipPlan::query()->get(['name', 'fee_sen', 'quota_sen', 'discount_percent'])->all());

        if ($plans === []) {
            return null;
        }

        // ADR-055 decision 2: the top tier, by discount, never by name.
        $top = collect($plans)->sortByDesc(fn ($plan) => (float) $plan->discount_percent)->first();
        $discount = (float) $top->discount_percent;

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
                (int) $top->quota_sen,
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

        return [
            'plan_name' => $top->name,
            'fee_from_sen' => (int) collect($plans)->min('fee_sen'),
            'member_price_sen' => $memberPriceSen,
            'saving_sen' => $saving,
            'typical_saving_percent' => $typical,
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

    private static function rm(int $sen): string
    {
        return 'RM'.number_format($sen / 100, 2);
    }
}
