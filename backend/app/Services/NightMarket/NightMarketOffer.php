<?php

namespace App\Services\NightMarket;

/**
 * ADR-141 decisions 12–15: a Night Market card offered at checkout, already
 * checked against the brand, the week, the verified email and the package
 * (NightMarketCheckout). It carries the card's cut, never a ringgit price:
 * OrderPricingResolver computes the price from the package's current cost.
 */
final readonly class NightMarketOffer
{
    public function __construct(
        public int $cardId,
        /** The verified email the card was dealt to; the order's email is overwritten with it (decision 2). */
        public string $email,
        public int $cutPermille,
        public bool $isCombo,
        public NightMarketTerms $terms,
    ) {}
}
