<?php

namespace App\Services\NightMarket;

/** ADR-141 decision 13: a card's price for one package, as computed now. Integer sen. */
final readonly class NightMarketQuote
{
    public function __construct(
        public int $priceSen,
        public int $savingSen,
        /** The cut actually applied, after clamping to the range (and the combo maximum). */
        public int $cutPermille,
        /** True when the profit floor, not the cut, set the price. */
        public bool $floorApplied,
    ) {}
}
