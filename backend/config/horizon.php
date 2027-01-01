<?php

use Illuminate\Support\Str;

return [

    /*
    |--------------------------------------------------------------------------
    | Horizon Name
    |--------------------------------------------------------------------------
    |
    | This name appears in notifications and in the Horizon UI. Unique names
    | can be useful while running multiple instances of Horizon within an
    | application, allowing you to identify the Horizon you're viewing.
    |
    */

    'name' => env('HORIZON_NAME'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Domain
    |--------------------------------------------------------------------------
    |
    | This is the subdomain where Horizon will be accessible from. If this
    | setting is null, Horizon will reside under the same domain as the
    | application. Otherwise, this value will serve as the subdomain.
    |
    */

    'domain' => env('HORIZON_DOMAIN'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Path
    |--------------------------------------------------------------------------
    |
    | This is the URI path where Horizon will be accessible from. Feel free
    | to change this path to anything you like. Note that the URI will not
    | affect the paths of its internal API that aren't exposed to users.
    |
    */

    'path' => env('HORIZON_PATH', 'horizon'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Redis Connection
    |--------------------------------------------------------------------------
    |
    | This is the name of the Redis connection where Horizon will store the
    | meta information required for it to function. It includes the list
    | of supervisors, failed jobs, job metrics, and other information.
    |
    */

    'use' => 'default',

    /*
    |--------------------------------------------------------------------------
    | Horizon Redis Prefix
    |--------------------------------------------------------------------------
    |
    | This prefix will be used when storing all Horizon data in Redis. You
    | may modify the prefix when you are running multiple installations
    | of Horizon on the same server so that they don't have problems.
    |
    */

    'prefix' => env(
        'HORIZON_PREFIX',
        Str::slug(env('APP_NAME', 'laravel'), '_').'_horizon:'
    ),

    /*
    |--------------------------------------------------------------------------
    | Horizon Route Middleware
    |--------------------------------------------------------------------------
    |
    | These middleware will get attached onto each Horizon route, giving you
    | the chance to add your own middleware to this list or change any of
    | the existing middleware. Or, you can simply stick with this list.
    |
    */

    'middleware' => ['web'],

    /*
    |--------------------------------------------------------------------------
    | Queue Wait Time Thresholds
    |--------------------------------------------------------------------------
    |
    | This option allows you to configure when the LongWaitDetected event
    | will be fired. Every connection / queue combination may have its
    | own, unique threshold (in seconds) before this event is fired.
    |
    */

    'waits' => [
        'redis:revalidation' => 60,
        'redis:orders' => 60,
        'redis:orders-reseller' => 60,
        // K-4: combo's supervisor runs on `redis-long` — the waits key is
        // connection-scoped, so `redis:orders-combo` would never match.
        'redis-long:orders-combo' => 60,
        // ADR-136: a model test queues ~80 calls on one worker; minutes of wait are normal there.
        'redis-long:cs-assistant' => 900,
        // Both run on `redis-long`; a `redis:` key here never matched and
        // fell back to 60s (2026-11-10). Their status broadcasts now go on
        // `default`, so only a run queued behind another run waits here;
        // 300 covers the longest sync seen (208s).
        'redis-long:price-sync' => 300,
        // One worker: a run queued behind a full OpenWA run waits up to its 900s.
        'redis-backups:backups' => 900,
        'redis:supplier-request-logs' => 300,
        // ADR-116: pacing spreads sends out via delayed dispatch, and a
        // delayed job doesn't count as waiting — so a real wait here means
        // the lane itself is stuck.
        'redis:whatsapp' => 600,
        // ADR-116 2026-11-14 addendum, decision 6: replies go at once, so a
        // minute of waiting means the reply lane is stuck.
        'redis:whatsapp-reply' => 60,
        // ADR-160: test orders are served last, so a wait there is normal.
        'redis:sandbox' => 900,
        'redis:reseller-test-webhooks' => 900,
    ],

    /*
    |--------------------------------------------------------------------------
    | Job Trimming Times
    |--------------------------------------------------------------------------
    |
    | Here you can configure for how long (in minutes) you desire Horizon to
    | persist the recent and failed jobs. Typically, recent jobs are kept
    | for one hour while all failed jobs are stored for an entire week.
    |
    */

    'trim' => [
        'recent' => 60,
        'pending' => 60,
        'completed' => 60,
        'recent_failed' => 10080,
        'failed' => 10080,
        'monitored' => 10080,
    ],

    /*
    |--------------------------------------------------------------------------
    | Silenced Jobs
    |--------------------------------------------------------------------------
    |
    | Silencing a job will instruct Horizon to not place the job in the list
    | of completed jobs within the Horizon dashboard. This setting may be
    | used to fully remove any noisy jobs from the completed jobs list.
    |
    */

    'silenced' => [
        // App\Jobs\ExampleJob::class,
    ],

    'silenced_tags' => [
        // 'notifications',
    ],

    /*
    |--------------------------------------------------------------------------
    | Metrics
    |--------------------------------------------------------------------------
    |
    | Here you can configure how many snapshots should be kept to display in
    | the metrics graph. This will get used in combination with Horizon's
    | `horizon:snapshot` schedule to define how long to retain metrics.
    |
    */

    'metrics' => [
        'trim_snapshots' => [
            'job' => 24,
            'queue' => 24,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Fast Termination
    |--------------------------------------------------------------------------
    |
    | When this option is enabled, Horizon's "terminate" command will not
    | wait on all of the workers to terminate unless the --wait option
    | is provided. Fast termination can shorten deployment delay by
    | allowing a new instance of Horizon to start while the last
    | instance will continue to terminate each of its workers.
    |
    */

    'fast_termination' => false,

    /*
    |--------------------------------------------------------------------------
    | Memory Limit (MB)
    |--------------------------------------------------------------------------
    |
    | This value describes the maximum amount of memory the Horizon master
    | supervisor may consume before it is terminated and restarted. For
    | configuring these limits on your workers, see the next section.
    |
    */

    'memory_limit' => 64,

    /*
    |--------------------------------------------------------------------------
    | Queue Worker Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may define the queue worker settings used by your application
    | in all environments. These supervisors and settings handle all your
    | queued jobs and will be provisioned by Horizon during deployment.
    |
    */

    // ADR-048 decision 3: one supervisor per queue, mirroring the three
    // dedicated queue-worker-* containers this replaces in
    // docker-compose.prod.yml (ADR-020 decision #5's head-of-line-blocking
    // isolation — a slow price-sync/backup run must never starve an
    // urgent order job, or vice versa). `balance: off` since each
    // supervisor already owns exactly one queue — nothing to balance
    // across. maxProcesses stays 1 everywhere — zero real production
    // traffic yet (ADR-021) — scale per-supervisor here once real order
    // volume justifies it, no container/compose change needed to do
    // that (Horizon manages its own worker count, unlike the old
    // `docker compose --scale` pattern).
    //
    // ADR-047 2026-09-28 addendum: `supervisor-price-sync`/
    // `supervisor-backups` originally matched their old queue-worker-*
    // container's `--tries=1` exactly (orders stayed `--tries=3`).
    // Bumped both to 3 here — safe for the queue's own real job
    // (SyncSupplierPricesJob/RunDatabaseBackupJob each declare their
    // own `public $tries = 1` at the class level, which Laravel's
    // worker honors over this supervisor default, so neither job's
    // retry behavior changes) — this only gives the generic
    // `Illuminate\Broadcasting\BroadcastEvent` job (PriceSyncRunUpdated/
    // BackupRunUpdated share these same two queues, no class-level
    // override of their own) real retries instead of one shot, closing
    // a silent-drop gap the addendum's own audit found.
    // 2026-11-10: those broadcasts moved to `default` (also tries 3), so
    // this bump now covers only jobs that don't pin their own `$tries`.
    'defaults' => [
        // ADR-048 addendum (2026-09-29, audit K-1): two lanes — `orders`
        // (storefront + affiliate) and `orders-reseller` (wallet orders:
        // portal/API/bot, Order::orderLane()) — one pool, auto-balanced,
        // at least one worker per lane so neither can starve the other.
        'supervisor-orders' => [
            'connection' => 'redis',
            'queue' => ['orders', 'orders-reseller'],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'minProcesses' => 1,
            'maxProcesses' => 4,
            'balanceMaxShift' => 1,
            'balanceCooldown' => 3,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 3,
            'timeout' => 60,
            'nice' => 0,
        ],
        // ADR-094 decision 8 (2026-09-15 addendum, decision 20's leg-count
        // fix; 2026-09-16 addendum — cap raised 3->5, timeout scaled with
        // it): a combo order's FulfillOrderJob makes up to 5 sequential
        // supplier HTTP calls (decision 20's total-legs cap), not the one
        // call supervisor-orders' 60s timeout was sized for — its own
        // queue/timeout tier so Horizon never kills a job mid-leg-sequence,
        // which would leave the order in a worse, unclassified state than
        // the needs_review this design deliberately routes real failures
        // to. 300s = 60s/leg x 5 legs, same per-leg headroom the original
        // 180s (60s x 3) used — real adapter HTTP timeout is only 10s plus
        // sub-second retries, so 60s/leg was already generous slack, not a
        // tight budget. tries=3 matches supervisor-orders — FulfillOrderJob's
        // own combo branch is leg-idempotent, so a whole-job retry just
        // resumes the not-yet-succeeded legs, never re-submits a
        // already-delivered one.
        // 2026-09-29 audit K-4: `redis-long` (retry_after 330s) — on
        // `redis`'s 90s a combo job still mid-legs would be re-handed to a
        // second worker once maxProcesses > 1.
        'supervisor-orders-combo' => [
            'connection' => 'redis-long',
            'queue' => ['orders-combo'],
            'balance' => 'off',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 3,
            'timeout' => 300,
            'nice' => 0,
        ],
        // 2026-10-14 (item 97, ADR-039 addendum): price sync and backups
        // are batch jobs whose runtime grows with the data — price sync hit
        // 54.5s and backups were killed at 60s every night 09-26..30
        // (TimeoutExceededException). 300s on `redis-long` (retry_after
        // 330s) instead of the generic 60s. A breach still fails loudly
        // (both jobs' failed()). The 300s applies per supplier: since
        // ADR-137 each runs in its own SyncSupplierCatalogJob. Measured
        // 2026-11-10: Digiflazz ~18s; Gamevion ~152s for 74 games, almost
        // all of it the 1.6s pause its 40/min pricelist limit forces, not
        // database work (a bulk upsert would save seconds). Ceiling: about
        // 140 chosen Gamevion games; past that, warn on the game picker.
        'supervisor-price-sync' => [
            'connection' => 'redis-long',
            'queue' => ['price-sync'],
            'balance' => 'off',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 3,
            'timeout' => 300,
            'nice' => 0,
        ],
        'supervisor-revalidation' => [
            'connection' => 'redis',
            'queue' => ['revalidation'],
            'balance' => 'off',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 3,
            'timeout' => 60,
            'nice' => 0,
        ],
        // ADR-039 2027-01-01 addendum: 900s for the OpenWA source, whose
        // archive outgrew 300s (run #197). RunDatabaseBackupJob pins its own 300s.
        'supervisor-backups' => [
            'connection' => 'redis-backups',
            'queue' => ['backups'],
            'balance' => 'off',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 3,
            'timeout' => 900,
            'nice' => 0,
        ],
        // ADR-051 — its own supervisor, same isolation reasoning as
        // every queue above: a burst of supplier calls logging
        // themselves must never sit in front of (or behind) an order
        // job. tries=1 matches LogSupplierRequestJob's own $tries —
        // losing an occasional debug-log row isn't worth a retry.
        'supervisor-supplier-request-logs' => [
            'connection' => 'redis',
            'queue' => ['supplier-request-logs'],
            'balance' => 'off',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 1,
            'timeout' => 30,
            'nice' => 0,
        ],
        // ADR-084 PR-3 decision 4 — the reseller delivery webhook's own
        // supervisor, same isolation reasoning as every queue above: a
        // reseller endpoint that is slow, hanging, or 5xx-ing through its
        // ~1-hour retry schedule must never sit in front of an order job.
        // tries=5 matches DeliverResellerWebhook's own $tries (the job's
        // backoff() spaces the attempts); timeout comfortably over the
        // job's own 10s HTTP timeout + 5s connect timeout.
        'supervisor-reseller-webhooks' => [
            'connection' => 'redis',
            // ADR-161: a test event waits for every live one, and needs no worker of its own.
            'queue' => ['reseller-webhooks', 'reseller-test-webhooks'],
            'balance' => 'off',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 5,
            'timeout' => 30,
            'nice' => 0,
        ],
        // ADR-151 decision 13: server-side tracking (GA4 MP, Meta CAPI,
        // TikTok Events API). Its own lane so a slow or failing vendor never
        // sits in front of an order job; tries=5 matches DeliverTrackingEvent.
        'supervisor-tracking' => [
            'connection' => 'redis',
            'queue' => ['tracking'],
            'balance' => 'off',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 5,
            'timeout' => 30,
            'nice' => 0,
        ],
        // ADR-116 decision 7: customer WhatsApp notifications. Exactly one
        // worker, never scaled: one send at a time is part of the anti-ban
        // posture, not a throughput choice. The per-recipient gap comes from
        // delayed dispatch (CustomerNotificationService::nextSendSlot()).
        // The job's own retryUntil()/maxExceptions override tries here, so a
        // pacing 429 release never counts as a failure.
        'supervisor-whatsapp' => [
            'connection' => 'redis',
            'queue' => ['whatsapp'],
            'balance' => 'off',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 3,
            'timeout' => 30,
            'nice' => 0,
        ],
        // ADR-116 2026-11-14 addendum, decision 6: bot replies to a reseller's
        // or supplier's command, with no pacing gap, on their own lane so a
        // slow customer send never holds one up. One worker keeps one group's
        // replies in order.
        'supervisor-whatsapp-reply' => [
            'connection' => 'redis',
            'queue' => ['whatsapp-reply'],
            'balance' => 'off',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 3,
            'timeout' => 30,
            'nice' => 0,
        ],
        // ADR-136 decision 33: customer-support model calls (the model test
        // now, Shadow drafts later) on their own lane, so a slow AI call never
        // holds up receipts on `whatsapp`. A draft is up to four model calls
        // of up to 30 s each, so it pops on `redis-long` (retry_after 330),
        // like supervisor-orders-combo. One worker: a model test is 80 calls.
        'supervisor-cs-assistant' => [
            'connection' => 'redis-long',
            'queue' => ['cs-assistant'],
            'balance' => 'off',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 1,
            'timeout' => 150,
            'nice' => 0,
        ],
        // The catch-all. Every job/listener above names its own queue via
        // onQueue()/broadcastQueue()/$queue, but a class that forgets to
        // (SendMembershipReceiptJob did — its receipt emails silently had
        // no worker in production until this was added; found during
        // ADR-077 PR-3) lands on 'default', and so do Laravel's own
        // framework jobs and any package job. Without this supervisor
        // those sit unprocessed forever with no error. tries=3/timeout=60
        // mirror supervisor-orders — the safe general default.
        // `whatsapp-lookup` (ADR-116 2026-11-03 addendum) is served only when
        // `default` is empty, so a burst of @lid checks never delays a
        // WhatsApp reply. `sandbox` (ADR-160 decision 6) comes last: a test
        // order waits for everything real, and needs no worker of its own.
        'supervisor-default' => [
            'connection' => 'redis',
            'queue' => ['default', 'whatsapp-lookup', 'sandbox'],
            'balance' => 'off',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 3,
            'timeout' => 60,
            'nice' => 0,
        ],
    ],

    'environments' => [
        'production' => [
            'supervisor-orders' => ['maxProcesses' => 4],
            'supervisor-orders-combo' => ['maxProcesses' => 2],
            'supervisor-price-sync' => ['maxProcesses' => 1],
            'supervisor-revalidation' => ['maxProcesses' => 1],
            'supervisor-backups' => ['maxProcesses' => 1],
            'supervisor-supplier-request-logs' => ['maxProcesses' => 1],
            'supervisor-reseller-webhooks' => ['maxProcesses' => 1],
            'supervisor-tracking' => ['maxProcesses' => 1],
            'supervisor-whatsapp' => ['maxProcesses' => 1],
            'supervisor-whatsapp-reply' => ['maxProcesses' => 1],
            'supervisor-cs-assistant' => ['maxProcesses' => 1],
            'supervisor-default' => ['maxProcesses' => 1],
        ],

        'local' => [
            'supervisor-orders' => ['maxProcesses' => 2],
            'supervisor-orders-combo' => ['maxProcesses' => 1],
            'supervisor-price-sync' => ['maxProcesses' => 1],
            'supervisor-revalidation' => ['maxProcesses' => 1],
            'supervisor-backups' => ['maxProcesses' => 1],
            'supervisor-supplier-request-logs' => ['maxProcesses' => 1],
            'supervisor-reseller-webhooks' => ['maxProcesses' => 1],
            'supervisor-tracking' => ['maxProcesses' => 1],
            'supervisor-whatsapp' => ['maxProcesses' => 1],
            'supervisor-whatsapp-reply' => ['maxProcesses' => 1],
            'supervisor-cs-assistant' => ['maxProcesses' => 1],
            'supervisor-default' => ['maxProcesses' => 1],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | File Watcher Configuration
    |--------------------------------------------------------------------------
    |
    | The following list of directories and files will be watched when using
    | the `horizon:listen` command. Whenever any directories or files are
    | changed, Horizon will automatically restart to apply all changes.
    |
    */

    'watch' => [
        'app',
        'bootstrap',
        'config/**/*.php',
        'database/**/*.php',
        'public/**/*.php',
        'resources/**/*.php',
        'routes',
        'composer.lock',
        'composer.json',
        '.env',
    ],
];
