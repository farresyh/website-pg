<?php

namespace App\Services\Supplier\Digiflazz\Seller;

/** One panel SKU as read in a run: its current seller and the sellers offered for it. */
final class SkuState
{
    /** @param  list<SellerOffer>  $offers */
    public function __construct(
        public readonly string $sku,
        public readonly string $currentSeller,
        /** The seller SKU the panel row has chosen; null when the row names none. */
        public readonly ?string $currentSkuId,
        public readonly int $currentPriceIdr,
        public readonly array $offers,
        /** Decision 3: a panel SKU we don't sell is never touched, but its seller still blocks its pair. */
        public readonly bool $ours,
    ) {}

    /** The offer actually chosen: matched by seller SKU, since one seller can list several. */
    public function currentOffer(): ?SellerOffer
    {
        foreach ($this->offers as $offer) {
            if ($this->currentSkuId !== null && $offer->skuId === $this->currentSkuId) {
                return $offer;
            }
        }

        return null;
    }
}
