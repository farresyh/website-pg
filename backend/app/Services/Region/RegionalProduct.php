<?php

namespace App\Services\Region;

/**
 * ADR-154 decisions 4 and 5, PR 5 addendum point 12: the products a region may
 * not sell. Each is Malaysia's today; `Region::sells()` is the one answer.
 */
enum RegionalProduct
{
    case Joki;
    case LoginTopUp;
    case NightMarket;
    /** The reseller price list (decision 5: resellers are Malaysia's). */
    case ResellerPriceList;
}
