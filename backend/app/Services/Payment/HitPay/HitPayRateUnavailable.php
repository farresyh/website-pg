<?php

namespace App\Services\Payment\HitPay;

use RuntimeException;

/** HitPay gave no rate through any probe method; a rate that was read but looks wrong is never this. */
final class HitPayRateUnavailable extends RuntimeException {}
