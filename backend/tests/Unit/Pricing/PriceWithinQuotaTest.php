<?php

namespace Tests\Unit\Pricing;

use App\Services\Pricing\MembershipPricingService;
use App\Services\Pricing\PricingService;
use PHPUnit\Framework\TestCase;

/**
 * ADR-027 2026-12-07 addendum, decision 1: the member discount stops at the
 * remaining quota. Standard 1200, member 1040 (saving 160).
 */
class PriceWithinQuotaTest extends TestCase
{
    private function quote(int $standard, int $member, int $quota): ?array
    {
        return (new MembershipPricingService(new PricingService))->priceWithinQuota($standard, $member, $quota);
    }

    public function test_enough_quota_is_the_full_member_price_and_debits_it(): void
    {
        $this->assertSame(['price_sen' => 1040, 'quota_sen' => 1040], $this->quote(1200, 1040, 1040));
        $this->assertSame(['price_sen' => 1040, 'quota_sen' => 1040], $this->quote(1200, 1040, 5000));
    }

    public function test_short_quota_discounts_only_its_share_rounded_for_the_platform_and_debits_all_of_it(): void
    {
        // 160 × 500 ÷ 1040 = 76.9 → 76 saved.
        $this->assertSame(['price_sen' => 1124, 'quota_sen' => 500], $this->quote(1200, 1040, 500));
    }

    public function test_the_18036_diamonds_example(): void
    {
        // RM1268.22 standard, RM1152.43 member, RM605 quota: RM60.78 saved.
        $this->assertSame(['price_sen' => 126822 - 6078, 'quota_sen' => 60500], $this->quote(126822, 115243, 60500));
    }

    public function test_no_quota_a_saving_that_rounds_to_zero_or_no_saving_is_no_member_price(): void
    {
        $this->assertNull($this->quote(1200, 1040, 0));
        $this->assertNull($this->quote(1200, 1040, 6)); // 160 × 6 ÷ 1040 = 0.9
        $this->assertNull($this->quote(1200, 1200, 5000));
        $this->assertNull($this->quote(1200, 1300, 5000));
    }
}
