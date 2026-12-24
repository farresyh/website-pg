<?php

namespace App\Services\Clip\Platform\YouTube;

use App\Services\Clip\Platform\ClipPlatformRefused;

/** Google answered, and refused: a bad code, a revoked refresh token, a rejected access token. */
final class YouTubeRefused extends ClipPlatformRefused {}
