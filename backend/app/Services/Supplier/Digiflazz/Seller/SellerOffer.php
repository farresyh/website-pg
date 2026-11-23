<?php

namespace App\Services\Supplier\Digiflazz\Seller;

use App\Services\Supplier\SupplierCutoff;
use Carbon\CarbonInterface;

/**
 * One seller SKU offered for one of our SKUs in the panel's "Pilih Seller"
 * list (`GET /api/v1/buyer/product/seller/{id}`), read 2026-11-23. A seller
 * can appear more than once, one row per seller SKU; `skuId` is the row.
 */
final class SellerOffer
{
    private const REQUIRED = ['id', 'seller', 'price', 'stock', 'unlimited_stock', 'start_cut_off', 'end_cut_off', 'status', 'status_sellerSku', 'reviewAvg', 'rating_qty'];

    public function __construct(
        /** The seller SKU: a seller can list several for one product, at different prices. */
        public readonly string $skuId,
        public readonly string $seller,
        public readonly int $priceIdr,
        public readonly float $reviewAvg,
        public readonly string $ratingQty,
        public readonly int $stock,
        public readonly bool $unlimitedStock,
        public readonly bool $multi,
        public readonly ?string $startCutOff,
        public readonly ?string $endCutOff,
        public readonly ?string $sla,
        public readonly bool $status,
        public readonly int $sellerSkuStatus,
    ) {}

    /** @param  array<string, mixed>  $row */
    public static function fromPanel(array $row): self
    {
        foreach (self::REQUIRED as $key) {
            if (! array_key_exists($key, $row)) {
                throw PanelException::shape('seller list', "missing `{$key}`");
            }
        }

        if (! is_string($row['id']) || $row['id'] === '' || ! is_string($row['seller']) || $row['seller'] === '' || ! is_numeric($row['price']) || (int) $row['price'] <= 0) {
            throw PanelException::shape('seller list', 'a seller without an id, a name or a positive price');
        }

        return new self(
            skuId: $row['id'],
            seller: $row['seller'],
            priceIdr: (int) $row['price'],
            reviewAvg: (float) ($row['reviewAvg'] ?? 0),
            ratingQty: (string) ($row['rating_qty'] ?? ''),
            stock: (int) $row['stock'],
            unlimitedStock: (bool) $row['unlimited_stock'],
            multi: (bool) ($row['multi'] ?? false),
            startCutOff: $row['start_cut_off'],
            endCutOff: $row['end_cut_off'],
            sla: $row['seller_details']['sla'] ?? null,
            status: (bool) $row['status'],
            sellerSkuStatus: (int) $row['status_sellerSku'],
        );
    }

    /**
     * Decision 1: why this seller can't serve now, or null when it can.
     * Nilai exactly 1.0 is skipped as the founder's script does (0 is "no
     * rating yet" and stays allowed). Cutoff reads ADR-147's WIB parser.
     */
    public function unavailableReason(CarbonInterface $at, int $cutoffBufferMinutes): ?string
    {
        return match (true) {
            ! $this->status || $this->sellerSkuStatus !== 1 => 'inactive',
            ! $this->unlimitedStock && $this->stock <= 0 => 'out_of_stock',
            (bool) SupplierCutoff::fromRaw($this->startCutOff, $this->endCutOff)?->contains($at, $cutoffBufferMinutes) => 'in_cutoff',
            (int) round($this->reviewAvg * 10) === 10 => 'rated_one',
            default => null,
        };
    }

    /** Decision 16: a snapshot row is written only when this changes. */
    public function fingerprint(): string
    {
        return implode('|', [$this->priceIdr, $this->stock, (int) $this->unlimitedStock, $this->reviewAvg, $this->ratingQty, $this->startCutOff, $this->endCutOff, (int) $this->status, $this->sellerSkuStatus]);
    }
}
