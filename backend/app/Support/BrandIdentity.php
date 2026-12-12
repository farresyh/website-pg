<?php

namespace App\Support;

use App\Models\Affiliate;
use App\Models\AffiliateBranding;

/**
 * The brand a customer sees in a message — the one lookup shared by
 * membership email (`TransactionalMailer`) and WhatsApp (`CustomerNotificationService`),
 * which used to resolve name and link separately (ADR-068 2026-10-13
 * addendum, decision 13).
 *
 * Name falls back the way the storefront header does (`BrandingController`):
 * store name, then business name. `origin` is `Affiliate::canonicalOrigin()`
 * (ADR-120). `AffiliateBranding` carries the tenant scope, so it is read
 * without it — callers run outside the affiliate guard (queue jobs).
 */
final readonly class BrandIdentity
{
    public function __construct(
        public string $name,
        public ?string $logoUrl,
        public string $origin,
        // ADR-116 2026-12-06 fourth addendum: the logo as emails show it.
        public ?string $emailLogoUrl = null,
    ) {}

    public static function of(?int $affiliateId): self
    {
        $affiliate = $affiliateId === null ? null : Affiliate::withTrashed()->find($affiliateId);
        $branding = $affiliate === null
            ? null
            : AffiliateBranding::withoutAffiliateScope()->where('affiliate_id', $affiliate->id)->first();

        return new self(
            name: $branding?->store_name ?: ($affiliate?->business_name ?: 'PekanGame'),
            logoUrl: $branding?->logo_url,
            origin: $affiliate?->canonicalOrigin() ?? rtrim((string) config('services.storefront.url'), '/'),
            emailLogoUrl: $branding?->email_logo_url,
        );
    }

    public function host(): string
    {
        return (string) parse_url($this->origin, PHP_URL_HOST);
    }

    /** The order's status page on this brand, for a message (WhatsApp, email). */
    public function orderStatusUrl(string $orderNumber): string
    {
        return self::orderStatusUrlAt($this->origin, $orderNumber);
    }

    /**
     * The one builder of the order-status link (ADR-116 2026-12-06 addendum,
     * decision 8). Checkout passes the request's own origin rather than the
     * brand's canonical one: the payment return must land on the host the
     * order was placed on (2026-12-06 second addendum, E).
     */
    public static function orderStatusUrlAt(string $origin, string $orderNumber): string
    {
        return rtrim($origin, '/').'/order/status/'.rawurlencode($orderNumber);
    }
}
