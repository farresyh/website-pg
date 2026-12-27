<?php

namespace Tests\Support;

use App\Models\Affiliate;
use App\Models\AffiliateDomain;
use App\Models\AffiliateMembershipTier;
use App\Models\AffiliateSubscription;
use App\Models\EventPromo;
use App\Services\Affiliate\AffiliateDomainStatus;
use App\Services\Affiliate\AffiliateSubscriptionStatus;
use App\Services\Campaign\EventPromoService;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;

/** ADR-158: an affiliate's brand with a balance, and event promos on it or on an owned brand. */
trait EventPromoFixtures
{
    private const AFFILIATE_HOST = ['X-Storefront-Host' => 'shop.acme.com'];

    /** Markup 10%, wholesale tier at 20%: a package costing 421 sells at 556 and earns the affiliate 51. */
    private function affiliateWithBalance(int $balanceSen, AffiliateSubscriptionStatus $status = AffiliateSubscriptionStatus::Active, int $feeSen = 5000): Affiliate
    {
        $affiliate = Affiliate::query()->forceCreate([
            'business_name' => 'Acme', 'markup_pct' => 10, 'max_markup_pct' => 30, 'status' => 'active',
            'bank_name' => 'Maybank', 'bank_account_no' => '1234567', 'bank_account_holder' => 'Acme',
        ]);
        $tier = AffiliateMembershipTier::query()->create(['name' => 'Silver', 'monthly_fee_sen' => $feeSen, 'markup_percent' => 20, 'is_active' => true, 'sort_order' => 1]);
        AffiliateSubscription::query()->create([
            'affiliate_id' => $affiliate->id, 'affiliate_membership_tier_id' => $tier->id, 'status' => $status,
            'current_period_started_at' => now(), 'next_charge_at' => now()->addDays(30),
        ]);
        AffiliateDomain::query()->create([
            'affiliate_id' => $affiliate->id, 'hostname' => 'shop.acme.com', 'status' => AffiliateDomainStatus::Active,
            'is_primary' => true, 'payments_approved_at' => now(),
        ]);

        if ($balanceSen !== 0) {
            app(LedgerService::class)->credit(LedgerOwnerType::Affiliate, $affiliate->id, $balanceSen, 'adjustment');
        }

        return $affiliate;
    }

    /** @param  array<string, mixed>  $overrides */
    private function eventPromo(Affiliate $brand, array $overrides = []): EventPromo
    {
        return app(EventPromoService::class)->create($brand, [
            'name' => 'Christmas', 'code' => 'XMAS5', 'discount_percent' => 5, 'budget_sen' => 3000,
            'starts_at' => now()->subMinute()->toIso8601String(), 'ends_at' => now()->addDays(5)->toIso8601String(),
            'agreement_note' => 'Agreed on WhatsApp',
            ...$overrides,
        ]);
    }
}
