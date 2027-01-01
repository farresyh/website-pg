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
        /** On in the panel (2027-01-01 addendum). A code switched off there is never touched, but its seller still blocks its pair. */
        public readonly bool $enabled,
        /** We sell it: it chooses its seller before a code of its pair that we don't. */
        public readonly bool $sold,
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
