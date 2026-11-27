<?php

namespace App\Services\NightMarket;

use RuntimeException;

/** ADR-141: a card offered at checkout that cannot be used. The message is customer-facing. */
final class NightMarketCardUnavailableException extends RuntimeException {}
