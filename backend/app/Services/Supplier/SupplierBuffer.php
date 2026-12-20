<?php

namespace App\Services\Supplier;

use Carbon\CarbonImmutable;

/**
 * ADR-115 2026-12-20 addendum: one supplier's buffer at a moment. Amounts
 * are in the supplier's own currency; the MYR figures are at the landed
 * rate, null for a supplier with no rate yet. Times are instants (UTC).
 */
final readonly class SupplierBuffer
{
    public function __construct(
        public float $balance,
        public ?float $floor,
        public float $forecast,
        public float $marginPct,
        public float $required,
        public float $urgent,
        public int $coverHours,
        public int $urgentHours,
        public CarbonImmutable $coversUntil,
        public ?CarbonImmutable $busiestFrom,
        public ?CarbonImmutable $busiestTo,
        public ?float $balanceMyr,
        public ?float $requiredMyr,
        public ?float $urgentMyr,
    ) {}

    public function isShort(): bool
    {
        return $this->balance < $this->required;
    }

    /** Below what the busiest `urgentHours` of the last 60 days spent: a stretch like that would empty it. */
    public function isUrgent(): bool
    {
        return $this->balance < $this->urgent;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'balance' => $this->balance,
            'floor' => $this->floor,
            'forecast' => $this->forecast,
            'margin_pct' => $this->marginPct,
            'required' => $this->required,
            'urgent' => $this->urgent,
            'cover_hours' => $this->coverHours,
            'urgent_hours' => $this->urgentHours,
            'covers_until' => $this->coversUntil->toIso8601String(),
            'busiest_from' => $this->busiestFrom?->toIso8601String(),
            'busiest_to' => $this->busiestTo?->toIso8601String(),
            'balance_myr' => $this->balanceMyr,
            'required_myr' => $this->requiredMyr,
            'urgent_myr' => $this->urgentMyr,
            'is_short' => $this->isShort(),
            'is_urgent' => $this->isUrgent(),
        ];
    }
}
