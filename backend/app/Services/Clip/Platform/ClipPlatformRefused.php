<?php

namespace App\Services\Clip\Platform;

use RuntimeException;

/** The platform answered, and refused: a bad code, a revoked or rotated refresh token, a rejected access token. */
class ClipPlatformRefused extends RuntimeException {}
