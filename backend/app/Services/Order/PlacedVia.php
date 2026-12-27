<?php

namespace App\Services\Order;

/**
 * ADR-104 2026-10-08 addendum R16 — the door an order came in through.
 * Not who owns it (that is `affiliate_id` / `wallet_reseller_id`, the
 * Orders list "Source"), and not `channel_code` (CHIP's payment
 * channel). A reseller-wallet order is `ResellerApi`, `ResellerBot` or
 * `ResellerPortal` (ADR-159).
 */
enum PlacedVia: string
{
    case Storefront = 'storefront';
    case ResellerApi = 'reseller_api';
    case ResellerBot = 'reseller_bot';
    case ResellerPortal = 'reseller_portal';
    case Sandbox = 'sandbox';
}
