<?php

namespace App\Services\Clip\Platform;

use RuntimeException;

/** The platform could not be asked (timeout, outage). The clipper may try again (F5's "Try again"). */
final class ClipPlatformUnavailable extends RuntimeException {}
