<?php

namespace App\Services\Supplier\Digiflazz\Seller;

/** One panel SKU as read in a run: its current seller and the sellers offered for it. */
final class SkuState
{
    /** @param  list<SellerOffer>  $offers */
    public function __construct(
        public readonly string $sku,
        public readonly string $currentSeller,
        public readonly int $currentPriceIdr,
        public readonly array $offers,
        /** Decision 3: a panel SKU we don't sell is never touched, but its seller still blocks its pair. */
        public readonly bool $ours,
    ) {}

    public function offer(string $seller): ?SellerOffer
    {
        foreach ($this->offers as $offer) {
            if ($offer->seller === $seller) {
                return $offer;
            }
        }

        return null;
    }
}
