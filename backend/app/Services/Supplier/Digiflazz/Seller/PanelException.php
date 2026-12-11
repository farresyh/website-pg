<?php

namespace App\Services\Supplier\Digiflazz\Seller;

use RuntimeException;

/**
 * ADR-146 decisions 8 and 11: anything the buyer panel answers that the
 * optimizer can't trust stops the run. `sessionExpired` (a login or a
 * Cloudflare check) tells the founder to open Chrome rather than look for a
 * code fault; `relayLost` means Chrome stopped answering (2026-12-10
 * addendum, Q11).
 */
final class PanelException extends RuntimeException
{
    public const RELAY_LOST = 'Chrome stopped answering';

    public static function sessionExpired(int $status): self
    {
        $e = new self("The Digiflazz panel session has expired (HTTP {$status}). Log in to the panel in the PekanGame Bot Chrome.");
        $e->sessionExpired = true;

        return $e;
    }

    public static function challenge(): self
    {
        $e = new self('Cloudflare is checking the PekanGame Bot Chrome. Open the Digiflazz panel tab there and pass the check.');
        $e->sessionExpired = true;

        return $e;
    }

    public static function relayLost(): self
    {
        return new self(self::RELAY_LOST.' for '.PanelRelay::ANSWER_TIMEOUT_SECONDS.' seconds. The next run reads every SKU again from the first; switches already saved stay.');
    }

    public static function shape(string $step, string $detail): self
    {
        return new self("Unexpected Digiflazz panel response at {$step}: {$detail}");
    }

    public bool $sessionExpired = false;
}
