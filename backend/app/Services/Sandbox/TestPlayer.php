<?php

namespace App\Services\Sandbox;

/**
 * ADR-161 decision 3: the player IDs a test key accepts. Each one plays a
 * scenario. Published in the partner docs, so a value never changes meaning.
 * Fifteen digits: valid for every game's ID rule, and longer than the IDs
 * players really have.
 */
enum TestPlayer: string
{
    case Delivered = '999000000000001';
    case Failed = '999000000000002';
    case PendingDelivered = '999000000000003';
    case PendingFailed = '999000000000004';
    case NeedsReview = '999000000000005';
    case Cutoff = '999000000000006';
    case ComboPartial = '999000000000007';
    /** No scenario: the order is refused, as one the balance cannot pay for. */
    case InsufficientBalance = '999000000000008';

    /** A partner is promised a refund after every failure, so theirs always refunds. */
    public function scenario(): ?SandboxScenario
    {
        return match ($this) {
            self::Delivered => SandboxScenario::Delivered,
            self::Failed => SandboxScenario::FailedRefunded,
            self::PendingDelivered => SandboxScenario::PendingDelivered,
            self::PendingFailed => SandboxScenario::PendingFailedRefunded,
            self::NeedsReview => SandboxScenario::NeedsReview,
            self::Cutoff => SandboxScenario::Cutoff,
            self::ComboPartial => SandboxScenario::ComboPartial,
            self::InsufficientBalance => null,
        };
    }
}
