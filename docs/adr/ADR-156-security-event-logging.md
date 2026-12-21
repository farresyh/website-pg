# ADR-156: Security event logging — request context on every log line, planned rejections not reported, 90-day retention

> **Standing (2026-12-21):** In force.

**Status:** Accepted, 2026-12-21. Asked for by the founder in Malay after a read-only security check of production ("ada cubaan penetrate masuk atau bypass?"), then stress-tested against the code and `vendor/` before building.

## Context

- The 2026-12-21 check found 7 CHIP webhooks rejected for a bad signature on 2026-12-20 (no money moved; both nearby orders Failed, no `paid_at`). The line said only `{"gateway":"chip"}`: no sender IP, so CHIP misconfiguration could not be told from a forgery. The admin and partner login lines carry an IP by hand; the webhook rejections (payment, OpenWA, Gamevion, Digiflazz) and most other lines do not.
- `api.`'s nginx access log is off (Forge default), so the app log is the only record of who called.
- `laravel.log` is rotated by Forge's logrotate (`/etc/logrotate.d/forge-3397779`: weekly, `rotate 2`), so prod keeps 2–3 weeks. That file is outside git and is lost on a box rebuild (ADR-114 rebuilt the box once).
- ADR-074 2026-10-08 addendum decision 6 says a Reseller API request with no key or a wrong key is anonymous noise and is not logged (`ResellerApiRejectionLog`). The render hook in `bootstrap/app.php` answered it, but Laravel still *reported* the exception: prod held 34 `production.ERROR` lines with a stack trace each for those requests.

## Decision

1. **One listener sets the request's log context.** `App\Listeners\Logging\AddRequestLogContext`, on `RouteMatched`, puts `ip`, `method` and `route` into Laravel's `Context`. Context is appended to every log line of the request and travels into the jobs it dispatches. No log call adds an IP by hand from now on; the existing ones that do are left as they are.
   - **`route` is the matched pattern** (`api/payments/handoff/{token}`), **never the path or query**: a path holds secrets (payment hand-off token, supplier login link `/s/{token}`, onboarding stage-two token, order number as ownership proof). A future route with a token is safe by default.
   - `RouteMatched`, not a global middleware: a global middleware runs before routing and has no pattern. It also covers every route file (api, web, ai, clipper) with one registration, and runs after TrustProxies, so `ip` is the real client behind Cloudflare.
2. **A `ResellerApiException` is never reported** (`$exceptions->dontReport(...)`). All 14 of its kinds are planned 4xx answers; none stands for a server error, so no real failure is hidden. A known reseller's rejection is still logged once by `ResellerApiRejectionLog`.
3. **Production keeps 90 days of app log**, set in the repo: the `daily` channel writes to `storage/logs/daily/laravel-YYYY-MM-DD.log` and Laravel deletes files older than `LOG_DAILY_DAYS` (default 90). Its own folder, because Forge's logrotate glob (`storage/logs/*.log`) would rotate the daily files a second time. Prod switches with `LOG_STACK=daily`.

## Rationale

- One seam instead of an IP on each log call: every line, today's and future ones, gets the sender, and no developer has to remember it.
- Checked in `vendor/` before building: `ContextLogProcessor` adds Context to each record's `extra`; the queue's `JobProcessing` listener calls `Context::hydrate()`, which flushes first, so one job's IP never leaks into the next job on the same worker.
- Retention in config survives a box rebuild and is reviewed in a PR; an edit to a root-owned logrotate file is neither. 90 days covers a dispute or an incident found weeks later; the log is about 160 KB today, and the disk has 63 GB free.
- The customer IP is already stored for rate limiting and the checkout velocity guard, so putting it on log lines adds no new kind of personal data; the 90-day limit bounds it.

## Consequence to track

- Forge's log viewer reads `storage/logs/laravel.log`, which stops growing after the switch. Read the daily files over SSH, or `php artisan pail`.
- A line logged outside a request (scheduler, a job dispatched by the scheduler) has no `ip`/`route`; that is expected.
- nginx access logging on `api.` stays off; turn it on only if request-level traffic analysis is ever needed.
