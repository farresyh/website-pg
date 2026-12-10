<?php

namespace App\Services\Accounting;

use RuntimeException;

/** A payout that is never recorded automatically; its reason is kept and alerted (ADR-022 2026-12-10 addendum). */
final class UnrecordablePayoutException extends RuntimeException {}
