<?php

namespace App\Services\Supplier\Digiflazz\Seller;

/** What the optimizer would do (or did) to one SKU: a switch, or a skip it reports. */
final class SellerDecision
{
    public const SWITCH = 'switch';

    public const SKIP = 'skip';

    public function __construct(
        public readonly string $sku,
        public readonly string $action,
        public readonly string $reason,
        public readonly string $fromSeller,
        public readonly int $fromPriceIdr,
        public readonly ?string $toSeller = null,
        public readonly ?int $toPriceIdr = null,
    ) {}
}
