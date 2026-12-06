<?php

namespace App\Services\Clipper;

/**
 * ADR-148 S5: a suspended clipper has no session and is refused at login and on every route.
 * A closed one (Terms §9, 2026-12-06 addendum) is the same at the door, has no platform data
 * left, can never be reopened, and is still paid its balance (only suspension withholds it).
 */
enum ClipperStatus: string
{
    case Active = 'active';
    case Suspended = 'suspended';
    case Closed = 'closed';
}
