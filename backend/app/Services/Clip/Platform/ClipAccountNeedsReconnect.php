<?php

namespace App\Services\Clip\Platform;

/**
 * ADR-148 PR 7 (M2, M3): the platform refused the account's tokens. A kind of "unavailable", so
 * the 12-hour check skips the account and changes nothing (never "video missing"); a submission
 * asks the clipper to reconnect.
 */
final class ClipAccountNeedsReconnect extends ClipPlatformUnavailable {}
