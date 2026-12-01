<?php

namespace App\Services\Clipper;

/** ADR-148 S5: a suspended clipper has no session and is refused at login and on every route. */
enum ClipperStatus: string
{
    case Active = 'active';
    case Suspended = 'suspended';
}
