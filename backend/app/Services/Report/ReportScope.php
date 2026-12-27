<?php

namespace App\Services\Report;

use App\Models\Order;
use App\Services\Region\Region;
use Illuminate\Database\Eloquent\Builder;

/**
 * What a Reports figure is narrowed to (ADR-154 decision 28): an
 * Affiliate's storefront sales, a region, both, or the whole company. Every
 * Reports query takes one, so a new filter is one field here, not a
 * parameter threaded through every method.
 */
final readonly class ReportScope
{
    public function __construct(
        public ?int $affiliateId = null,
        public ?Region $region = null,
        /** @var ?list<int> the orders that redeemed one of these codes (ADR-158) */
        public ?array $promoCodeIds = null,
    ) {}

    public static function all(): self
    {
        return new self;
    }

    /**
     * The bridges and the company-level lines (reseller rebates) exist only
     * here: they reconcile to the books, which have no affiliate or region.
     */
    public function isCompanyWide(): bool
    {
        return $this->affiliateId === null && $this->region === null && $this->promoCodeIds === null;
    }

    /** Narrow an orders query, or a query joined to `$table` as orders. */
    public function applyToOrders(Builder $query, string $table = 'orders'): Builder
    {
        if ($this->affiliateId !== null) {
            (new Order)->scopeSoldByAffiliate($query, $this->affiliateId, $table);
        }

        if ($this->region !== null) {
            $query->where("{$table}.region", $this->region->value);
        }

        if ($this->promoCodeIds !== null) {
            $query->whereIn("{$table}.promo_code_id", $this->promoCodeIds);
        }

        return $query;
    }
}
