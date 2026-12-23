<?php

namespace App\Services\Clip\Platform\TikTok;

use App\Services\Clip\Platform\ClipPlatformRefused;

/** TikTok answered, and refused: a bad code, a revoked or rotated refresh token, a rejected access token. */
final class TikTokRefused extends ClipPlatformRefused {}
