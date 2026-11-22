<?php

namespace App\Support;

/**
 * Western Indonesia Time (UTC+7, no DST): the zone Digiflazz's cutoff
 * times are written in (ADR-147 decision 2). The one home for it; nothing
 * else names `Asia/Jakarta`. Shown to customers only after converting to
 * the display zone (MalaysiaTime today).
 */
final class WibTime
{
    public const TIMEZONE = 'Asia/Jakarta';
}
