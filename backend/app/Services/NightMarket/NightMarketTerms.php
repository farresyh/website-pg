<?php

namespace App\Services\NightMarket;

use App\Models\PlatformSettings;

/**
 * ADR-141 decision 13: the panel settings the card price is computed from,
 * read once from Settings → Platform. Integers only: permille of markup
 * for the cut, basis points of cost for the profit floor, sen for the
 * minimum saving.
 */
final readonly class NightMarketTerms
{
    public function __construct(
        public int $minCutPermille,
        public int $maxCutPermille,
        public int $comboMaxCutPermille,
        public int $minProfitBps,
        public int $minSavingSen,
    ) {}

    public static function from(PlatformSettings $settings): self
    {
        return new self(
            minCutPermille: (int) $settings->night_market_min_cut_permille,
            maxCutPermille: (int) $settings->night_market_max_cut_permille,
            comboMaxCutPermille: (int) $settings->night_market_combo_max_cut_permille,
            minProfitBps: (int) $settings->night_market_min_profit_bps,
            minSavingSen: (int) $settings->night_market_min_saving_sen,
        );
    }

    /** The highest cut a package can get: a combo's own maximum, else the range's. */
    public function maxCutFor(bool $isCombo): int
    {
        return $isCombo ? min($this->comboMaxCutPermille, $this->maxCutPermille) : $this->maxCutPermille;
    }
}
