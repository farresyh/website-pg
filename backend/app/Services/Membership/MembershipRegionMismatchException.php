<?php

namespace App\Services\Membership;

use App\Services\Region\Region;
use RuntimeException;

/**
 * ADR-154 2026-12-15 PR 5 addendum, point 8: a fee paid in one region for a
 * membership still active in another. Nothing was applied; the payment waits
 * for the founder.
 */
final class MembershipRegionMismatchException extends RuntimeException
{
    public static function between(Region $membership, Region $paid): self
    {
        return new self("This membership is active in {$membership->value}; a {$paid->value} payment cannot extend it.");
    }
}
