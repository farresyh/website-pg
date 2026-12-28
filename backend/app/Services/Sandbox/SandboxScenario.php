<?php

namespace App\Services\Sandbox;

/**
 * ADR-160 decision 2: what the simulated supplier does with a test order.
 * Stored with the order, so every process that touches it (a request, a
 * queue worker, the sweep) plays the same story.
 */
enum SandboxScenario: string
{
    case Delivered = 'delivered';
    case Failed = 'failed';
    case PendingDelivered = 'pending_delivered';
    case PendingFailed = 'pending_failed';
    case NeedsReview = 'needs_review';
    case FailedRefunded = 'failed_refunded';
    case PendingFailedRefunded = 'pending_failed_refunded';
    case ComboPartial = 'combo_partial';
    case Cutoff = 'cutoff';

    /** The scenarios whose failure pays itself back, as a live wallet order's does. */
    public const REFUNDS_ITSELF = [self::FailedRefunded, self::PendingFailedRefunded];

    /** Why this scenario cannot be played on such an order, or null when it can. */
    public function refusal(bool $isCombo, bool $isWallet): ?string
    {
        return match (true) {
            in_array($this, self::REFUNDS_ITSELF, true) && ! $isWallet => 'The automatic refund needs an order paid from a reseller test balance.',
            $this === self::ComboPartial && ! $isCombo => 'Partly delivered needs a combo package.',
            $this === self::Cutoff && $isCombo => 'A combo is not held through a supplier cutoff, so this needs a single package.',
            default => null,
        };
    }
}
