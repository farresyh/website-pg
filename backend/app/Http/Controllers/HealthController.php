<?php

namespace App\Http\Controllers;

use App\Services\OpenWa\OpenWaClient;
use App\Services\OpenWa\OpenWaSessionStatus;
use App\Services\Ops\HealthChecks;
use Illuminate\Http\JsonResponse;

/**
 * ADR-014: distinct from Laravel's own built-in `/up` route (which
 * only proves the app booted) — this checks the two dependencies
 * FulfillOrderJob actually needs to run: a live DB connection and a
 * reachable queue connection. Unauthenticated by design, same as any
 * infra health-check endpoint (nothing here reveals customer/order
 * data).
 *
 * The checks themselves (Horizon, the scheduler, the PHP code cache):
 * HealthChecks, shared with the admin MCP server (ADR-155).
 */
class HealthController extends Controller
{
    public function check(HealthChecks $health): JsonResponse
    {
        $checks = $health->run();
        $healthy = ! in_array(false, $checks, true);

        return response()->json(
            ['status' => $healthy ? 'ok' : 'degraded', 'checks' => $checks],
            $healthy ? 200 : 503,
        );
    }

    /**
     * PRD §16 item 95: a second uptime-monitor target. The Dashboard chip
     * only hears OpenWA's `session.status` webhooks, so a gateway that went
     * quiet tells nobody; this asks OpenWA directly and fails unless both
     * sessions are `ready`. The monitor alerts after 2 failed checks, since
     * OpenWA's own stream drops reconnect within seconds.
     *
     * ADR-116 2026-11-14 addendum, decision 11: a restricted session
     * (WhatsApp blocking new chats while the session stays `ready`) is down
     * too. The body says only `restricted`, never the kind or code.
     */
    public function whatsapp(OpenWaClient $resellerBot): JsonResponse
    {
        $live = [
            OpenWaSessionStatus::RESELLER_BOT => $resellerBot->sessionStatus(),
            OpenWaSessionStatus::CUSTOMER_SUPPORT => OpenWaClient::customerSupport()->sessionStatus(),
        ];

        $sessions = array_map(fn (array $s) => $s['restricted'] ? 'restricted' : $s['status'], $live);

        $healthy = array_diff($sessions, ['ready']) === [];

        return response()->json(
            ['status' => $healthy ? 'ok' : 'degraded', 'sessions' => $sessions],
            $healthy ? 200 : 503,
        );
    }
}
