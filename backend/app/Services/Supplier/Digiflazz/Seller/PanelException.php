<?php

namespace App\Services\Supplier\Digiflazz\Seller;

use RuntimeException;

/**
 * ADR-146 decisions 8 and 11: anything the buyer panel answers that the
 * optimizer can't trust stops the run. `sessionExpired` tells the admin to
 * paste a new cookie rather than look for a code fault.
 */
final class PanelException extends RuntimeException
{
    public static function sessionExpired(int $status): self
    {
        $e = new self("The Digiflazz panel session has expired (HTTP {$status}). Log in again and paste a new cookie.");
        $e->sessionExpired = true;

        return $e;
    }

    public static function shape(string $step, string $detail): self
    {
        return new self("Unexpected Digiflazz panel response at {$step}: {$detail}");
    }

    public bool $sessionExpired = false;
}
