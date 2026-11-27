<?php

namespace App\Services\Pricing;

/**
 * ADR-027 Phase 6 / its 2026-08-29 continued addendum decision 5. Every
 * order defaults to Standard (the column's own DB default) — only a
 * checkout that resolved a valid, quota-sufficient membership ever
 * stamps Member. `OrderResendService` branches on this to know whether
 * to recompute profit via PricingService (Standard) or
 * MembershipPricingService (Member).
 *
 * ADR-073 decision 4: a `Reseller` (wallet) order stamps `ResellerWallet`
 * — priced via `reseller_tiers.markup_percent`, distinct from both.
 *
 * ADR-060 decision 5: a third-party affiliate storefront order priced
 * against an active wholesale tier stamps `Affiliate` — wholesale base
 * `cost x (1 + tier.markup_percent)` plus the affiliate's own margin. An
 * affiliate whose tier has lapsed falls back to `Standard` (ADR-060
 * 2026-09-05 addendum, decision 3), never its own basis.
 *
 * ADR-126 decision 2: a joki order stamps `Fixed` — the selling price is
 * the server's rate-table price and the cost is the penjoki's payout
 * (price × payout share). No tier markup, member price or affiliate
 * margin. Its cost is locked: every path that could move it (resend,
 * retry, Manual Delivered, Bulk Markup) asks Order::isJoki().
 *
 * ADR-141 decision 14: a Night Market card order stamps `NightMarket` — the
 * card's cut of the package markup, floored at a profit of a share of cost,
 * on an owned brand only. A basis of its own, not "Standard plus a flag",
 * because a promo code is refused on any basis but Standard.
 */
enum PricingBasis: string
{
    case Standard = 'standard';
    case Member = 'member';
    case ResellerWallet = 'reseller-wallet';
    case Affiliate = 'affiliate';
    case Fixed = 'fixed';
    case NightMarket = 'night-market';

    /** The one human label per basis (item 63: exports hand-mapped two of four). */
    public function label(): string
    {
        return match ($this) {
            self::Standard => 'Standard',
            self::Member => 'Member',
            self::ResellerWallet => 'Reseller wallet',
            self::Affiliate => 'Affiliate',
            self::Fixed => 'Fixed (joki)',
            self::NightMarket => 'Night Market',
        };
    }
}
