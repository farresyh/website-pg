<?php

namespace App\Services\CsAssistant;

/** How the order behind a customer's burst was looked up, which decides how far its facts may steer the answer. */
enum CsOrderLookup
{
    /** The customer named it: the chat is about it. */
    case Named;

    /** They named none; this is their own open order (2026-12-27 third addendum). */
    case FoundForThem;

    /** They named a number that matches no order (2026-12-31 addendum, 2). */
    case NoMatch;
}
