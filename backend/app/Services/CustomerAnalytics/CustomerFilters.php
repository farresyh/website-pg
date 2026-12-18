<?php

namespace App\Services\CustomerAnalytics;

use App\Services\Region\Region;
use Carbon\CarbonImmutable;

/**
 * The Customer Analytics filters (ADR-049 2026-10-15 addendum). The date,
 * Affiliate and Reseller filters narrow which orders count toward a
 * customer's displayed figures; segment and search only pick which
 * customers the list shows, so the stat cards drop them (decision 5).
 *
 * `brandScoped` (ADR-149 decision 5): the customer's lifetime figures
 * (segment, repeat, first order, name) come from that Affiliate's own
 * orders only, so a brand never sees what a customer does elsewhere.
 */
final readonly class CustomerFilters
{
    public function __construct(
        public ?CarbonImmutable $from = null,
        public ?CarbonImmutable $toExclusive = null,
        public ?int $affiliateId = null,
        public ?int $resellerId = null,
        public ?CustomerSegment $segment = null,
        public ?string $search = null,
        public bool $brandScoped = false,
        // Item 229: the region the orders were bought in, as Reports' `ReportScope`.
        public ?Region $region = null,
    ) {}

    /** ADR-149: one Affiliate's own customers, lifetime figures included. */
    public static function forBrand(int $affiliateId, ?CarbonImmutable $from, ?CarbonImmutable $toExclusive): self
    {
        return new self($from, $toExclusive, $affiliateId, brandScoped: true);
    }

    public function withoutListFilters(): self
    {
        return new self($this->from, $this->toExclusive, $this->affiliateId, $this->resellerId, brandScoped: $this->brandScoped, region: $this->region);
    }
}
