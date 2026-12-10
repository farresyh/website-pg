<?php

namespace App\Services\Accounting;

use RuntimeException;

/** Another run recorded the payout first; this run's evidence file is removed and nothing is written. */
final class PayoutAlreadyRecordedException extends RuntimeException {}
