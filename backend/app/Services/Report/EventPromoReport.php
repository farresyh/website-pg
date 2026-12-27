<?php

namespace App\Services\Report;

use App\Models\EventPromo;
use App\Models\PromoCodeRedemption;
use App\Services\Affiliate\AffiliateFunds;
use Illuminate\Database\Eloquent\Collection;

/**
 * ADR-158: how event promos are doing, for the admin's tab and the portal
 * alike. Orders, sales and profit are Reports' own (`ReportQuery`); used
 * and held come from the redemptions, never a stored counter. A fixed
 * number of queries however many promos are asked for.
 */
final class EventPromoReport
{
    public function __construct(
        private readonly ReportQuery $query,
        private readonly AffiliateFunds $funds,
    ) {}

    /**
     * `used_sen` is the discount taken from the budget, unpaid and
     * undelivered orders included; `pending_sen` is that part of it.
     *
     * @param  Collection<int, EventPromo>  $promos
     * @return array<int, array{status: string, used_sen: int, pending_sen: int, held_sen: int, orders: int, sales_sen: int, platform_profit_sen: int, affiliate_profit_sen: int}> by promo id
     */
    public function figures(Collection $promos): array
    {
        $promos->loadMissing('code');
        $codeIds = $promos->pluck('code.id')->all();
        $scope = new ReportScope(promoCodeIds: $codeIds);

        $usage = PromoCodeRedemption::usageOf($codeIds);
        $held = $this->funds->heldFor($promos);
        $sales = $this->query->salesByGroup($this->query->scopedOrders(null, null, $scope), 'orders.promo_code_id');
        $profit = $this->query->profitByGroup(null, null, $scope, 'orders.promo_code_id');

        return $promos->mapWithKeys(function (EventPromo $promo) use ($usage, $held, $sales, $profit) {
            $code = $promo->code->id;

            return [$promo->id => [
                'status' => $promo->status($usage[$code]['used']),
                'used_sen' => $usage[$code]['used'],
                'pending_sen' => $usage[$code]['reserved'],
                'held_sen' => $held[$promo->id],
                'orders' => (int) ($sales->get($code)->orders_count ?? 0),
                'sales_sen' => (int) ($sales->get($code)->sales ?? 0),
                'platform_profit_sen' => $profit->get($code)['platform'] ?? 0,
                'affiliate_profit_sen' => $profit->get($code)['affiliate'] ?? 0,
            ]];
        })->all();
    }
}
