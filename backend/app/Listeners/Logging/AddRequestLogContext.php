<?php

namespace App\Listeners\Logging;

use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Context;

/**
 * ADR-156 decision 1: every log line written while serving a request names
 * its sender (`ip`), `method` and `route`, set once here instead of at each
 * log call. Laravel's Context reaches every line and the jobs this request
 * dispatches, and is reset at the start of each job.
 *
 * `route` is the matched pattern (`api/payments/handoff/{token}`), never the
 * path: a path can hold a secret (a hand-off token, a supplier login link,
 * an order number). `ip` is right because TrustProxies, a global middleware,
 * has already run when a route matches.
 */
class AddRequestLogContext
{
    public function handle(RouteMatched $event): void
    {
        Context::add([
            'ip' => $event->request->ip(),
            'method' => $event->request->method(),
            'route' => $event->route->uri(),
        ]);
    }
}
