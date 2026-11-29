<?php

namespace App\Support;

use App\Models\Affiliate;
use App\Models\AffiliateDomain;
use App\Services\Affiliate\AffiliateDomainStatus;

/**
 * The one host → brand rule (ADR-060; ADR-068 2026-11-29 addendum, decision
 * 12). Used by ResolveStorefrontBrand for every storefront request and by
 * every WhatsApp opt-in that names its store, so the two can never drift.
 *
 * - A primary host (deploy config, plus the host of `STOREFRONT_URL`, which
 *   is the primary brand's own canonical origin) is the primary brand.
 * - Otherwise an active, servable custom domain (a `www.` redirect twin never
 *   serves, ADR-060 second 2026-10-30 addendum) of an active affiliate.
 * - Anything else is unknown: null.
 */
final class StorefrontHost
{
    private function __construct(
        public readonly Affiliate $brand,
        /** Null for the primary brand, whose hosts are config, not rows. */
        public readonly ?AffiliateDomain $domain,
        public readonly string $host,
    ) {}

    /** Lower-case, no scheme, path, query or port. Null when nothing is left. */
    public static function normalise(?string $raw): ?string
    {
        $host = strtolower(trim((string) preg_replace(['#^[a-z]+://#i', '#[/?\#].*$#', '#:\d+$#'], '', trim((string) $raw))));

        return $host === '' ? null : $host;
    }

    public static function resolve(?string $raw): ?self
    {
        $host = self::normalise($raw);

        if ($host === null) {
            return null;
        }

        if (self::isPrimary($host)) {
            return new self(Affiliate::primary(), null, $host);
        }

        $domain = AffiliateDomain::query()
            ->servable()
            ->where('hostname', $host)
            ->where('status', AffiliateDomainStatus::Active)
            ->with(['affiliate' => fn ($q) => $q->with('subscription.tier')])
            ->first();

        // A soft-deleted affiliate makes `->affiliate` null (SoftDeletes);
        // a deactivated one (RES-5) is filtered by status here.
        if ($domain?->affiliate === null || ! $domain->affiliate->isActive()) {
            return null;
        }

        return new self($domain->affiliate, $domain, $host);
    }

    /** One of the primary brand's own hosts (expects a normalised host). */
    public static function isPrimary(string $host): bool
    {
        return in_array($host, (array) config('services.storefront.primary_hosts'), true)
            || $host === self::normalise((string) config('services.storefront.url'));
    }
}
