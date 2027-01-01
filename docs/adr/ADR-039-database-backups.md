# ADR-039: Database backups — app-level, host-agnostic backup/restore mechanism (BAK-1..5)

> **Standing (2027-01-01):** In force; decisions 1 and 8 revised by ADR-144 (excluded tables keep their structure; the restore test demands every table, excluded ones empty); decision 7's recipients revised by the 2026-12-20 addendum (every ops alert goes to Settings → Store "Alert emails", every active admin while it is empty); the OpenWA source has its own 900 s limit (2027-01-01 addendum). Build and live status: [`prd.md` §15](../prd.md). The text below is a dated record; a later addendum in this file overrides earlier text, including the **Status** line.

**Status:** Accepted — grilled 2026-08-26, built same day (next session, same branch `feature/backups-adr`). All 11 decisions implemented and live-verified (browser, not just `php artisan test`) against the real local dev DB (sqlite).

**Build addendum, 2026-08-26:** `spatie/laravel-backup` (v10.3.2) installed and configured per the 11 decisions below — `config/backup.php` (files excluded, database-only; disk from `BACKUP_DISK`; AES-256 encryption via `BACKUP_ARCHIVE_PASSWORD`; 7d/4w/6m retention via `BACKUP_KEEP_*` env vars; own notification channels disabled in favor of a custom listener); `config/database.php`'s `mysql`/`sqlite` connections both get `dump.exclude_tables = ['player_validations']`; new `backup_runs` table + `BackupRun` model (one row per run, mirrors `price_sync_runs`); `RunDatabaseBackupJob` (queue `backups`, same "thin trigger, real work off-thread" shape as `SyncSupplierPricesJob`) does `backup:run --only-db` → locates the archive → `BackupRestoreTester` (driver-aware: sqlite locally via a real `sqlite3` subprocess restore + `migrate:status`, mysql via `mysql`/`mysqldump` CLI against a throwaway database — decision 8) → records the outcome; `BackupFailureAlerter` (`Log::critical` + email every active `admin_users` row) is wired to spatie's raw `BackupHasFailed`/`CleanupHasFailed` events (`AppServiceProvider::boot()`) and called directly for the restore-test-failed case, which isn't a spatie event at all; `routes/console.php` schedules `app:run-backup --triggered-by=system` daily at 02:00 and `backup:clean` at 03:00 (inert-until-real-cron, same pattern as Price Sync); `Middleware\BackupController` (`/api/middleware/backups`, `super_admin`-only) — index/stats/store/show/download/destroy, **no restore endpoint** (decision 5). 10 feature tests (`BackupControllerTest`) + 4 unit tests (`BackupRestoreTesterTest`, proving the tester actually distinguishes a good dump from one with a missing table or a missing migration — not just that it runs) — full suite 797/797 green (up from 783/783). Admin UI: `/middleware/backups`, PrimeReact-Tailwind exclusively (`Button`/`Tag`/`DataTable`/`Dialog`) per ADR-038 decision 3/6 — see that ADR's own build addendum for the PrimeUI license gotcha this surfaced.

**Real gaps this build closed that the design session didn't anticipate:**
- `backend/composer.json`'s `dev` script (`queue:listen --queue=orders,price-sync`) didn't include the new `backups` queue — `RunDatabaseBackupJob` would have sat `queued` forever under local dev, the exact "stuck job, no queue worker" class of gotcha this project has hit before (Price Sync, 2026-07-27). Fixed: `--queue=orders,price-sync,backups`. `docker-compose.prod.yml` gained its own `queue-worker-backups` service, matching `queue-worker-orders`/`queue-worker-price-sync`'s existing per-queue isolation pattern (ADR-020 decision #5's rationale — a slow dump+restore-test cycle must never block, or be blocked by, an urgent order job).
- A first attempt at the session guard on the new Backups page used `useSyncExternalStore` (intended as decision 8's real fix, ahead of that migration) instead of the `useEffect`+`setState` pattern every other `/middleware/*` screen uses. It looked correct and fixed the targeted lint warning, but live-browser testing found it left a genuinely logged-in admin bounced to `/login` on a hard page load/refresh (only a client-side `<Link>` navigation worked) — `getServerSnapshot` returning `null` never got corrected by a real re-render outside of an actual SSR-hydration-mismatch path, which this fully-client-gated page doesn't hit. Reverted to the proven `useEffect`+`setState` pattern (verified working via `/middleware/price-sync`) rather than ship an unproven fix on an auth gate; decision 8's `useClientSession()` hook is still unbuilt and now flagged with this specific failure mode for whoever attempts it next.

**Context:** `docs/prd.md` §15 lists Backups (BAK-1..5) as `⬜ Not started`, backend and Admin UI alike. Confirmed this session via a real filesystem/`composer.json` search: zero backup mechanism exists anywhere in `backend/` — no package, no script, nothing. This is a genuinely new architecture area for a money-critical system (`orders`, `ledger_entries`, `withdrawals`, `vouchers` all hold real value and real customer PII, per `backend/CLAUDE.md`'s own stated invariants).

`ADR-020` already decided production's database shape — DigitalOcean Managed MySQL, which itself provides automated backups and point-in-time recovery as part of the managed service. That could make this ADR look redundant, but it isn't: `ADR-037` separately decided staging runs a **containerized** MySQL on the shared droplet, with no such managed backup, and today — pre-launch, host not yet provisioned — even local dev has nothing. This ADR is scoped as an **application-level, host-agnostic feature** (the Admin UI tracker lists it with its own screen, not as pure ops-infra), not a restatement of `ADR-020`'s infra-level snapshot. `ADR-020` decision #1's separate Droplet Backups add-on (whole-disk snapshot) remains complementary and untouched by this ADR — one recovers the whole box, this one recovers just the database from an independent, queryable, host-agnostic source.

One real tension surfaced while grilling scope: `ADR-021`'s `PrunePlayerValidationsCommand` deletes `player_validations` rows after 7 days specifically for PII-retention reasons. A raw full-DB backup that retains those rows for the backup's own retention window would silently undo that policy's intent.

Deployment/hosting provisioning (`ADR-020`/`ADR-037`'s territory) and payment-gateway work are explicitly out of scope for this ADR — it decides backup mechanism and policy, not where a bucket physically lives.

**Decision:**

1. **Scope: a full database dump, every table, except `player_validations`.** A partial (money-tables-only) backup can't reconstruct a working system — `games`/`packages`/`admin_users`/settings are all needed for the app to function after a restore. `player_validations` is excluded by name specifically to preserve `ADR-021`'s 7-day PII-retention guarantee; nothing else is excluded.
2. **Trigger: both scheduled and manual.** A scheduled daily run follows this project's established `Schedule::call()` pattern (`routes/console.php`), inert until a real OS cron exists on a deployed host — same as Price Sync/payment-reconciliation/player-validation-pruning. A manual "Backup Now" action is also exposed (Admin UI, decision 9) for on-demand snapshots before a risky operation (a big Price Sync, a migration).
3. **Storage: the Laravel `Storage` filesystem-disk abstraction, local disk by default.** Mirrors Image Gallery's (`IMG-1/2`) own established precedent exactly — a later swap to a real S3-compatible bucket (Spaces, once host decisions are live) costs a disk-config change, not a rewrite. This ADR does not choose or provision that literal bucket.
4. **Backup archives are encrypted at rest (password-protected).** The dump contains real customer PII (email, phone) and real money/order history — matches this project's own security-conscious history (the `foundation-security.md` hardening pass).
5. **Restore is CLI/artisan-only, never a self-service Admin UI action.** A bad restore can silently roll back real ledger/order/withdrawal state to a stale point — a more destructive single action than anything else in this system, including a withdrawal. Deliberate friction (SSH/server access required) guards against an accidental one-click catastrophe; the Admin UI (decision 9) only lists and downloads backups, it never restores one.
6. **Retention: 7 daily + 4 weekly + 6 monthly, auto-thinning, config-adjustable.** Matches this project's own established pattern for a tunable operational threshold (e.g. `WITHDRAWAL_MAKER_CHECKER_THRESHOLD_SEN`) rather than a hardcoded constant. Sized for today's pre-launch scale (~125 orders/day per `ADR-020`'s own capacity analysis); revisit only if real volume or storage cost make it a real trade-off.
7. **Failure alerting: `Log::critical()` plus an email to admin users on any failed backup run — not gated on `SET-9`'s Telegram sender, which isn't built yet.** A backup job that fails silently for weeks is the same class of gap `ADR-020`'s own addendum already found for outage detection generally; this doesn't wait on an unrelated, unbuilt feature to close it. Reuse the Telegram path later once `SET-9` itself ships — not a blocker here.
8. **Every backup run is restore-tested automatically: restore into a throwaway database, then a sanity check (row count > 0, `migrate:status` clean).** An untested backup — one never proven to actually restore — is worth nothing; matches this project's own established "docs/assumptions alone aren't enough" discipline (the Xendit customer-object gotcha, the Gamevion `telp`-format bug, the concurrency suite's real-subprocess proofs). This restore-test result is itself recorded per run, not just pass/fail logged and discarded.
9. **Admin UI: `/middleware/backups` — a new ops-tooling screen, same tier as Price Sync/Sandbox/Validators/Product Manager, not `/admin/*`'s business-data-CRUD pattern.** One unified history table covering every run regardless of trigger (scheduled or manual), showing status (success/failed), size, timestamp, and the decision 8 restore-test result — a failed run is visible here directly, not only in the decision 7 email. A "Backup Now" button triggers decision 2's manual path. No restore action anywhere in this screen (decision 5).
10. **Access: `admin.role:super_admin` only** — same tier as Settings/Price Sync/SEO, all platform-wide config/ops screens, no reseller self-service portal yet (matches this project's own repeated reasoning for that tier).
11. **Implementation tool: `spatie/laravel-backup`.** The de facto standard Laravel package for exactly this shape — dump + archive + any Laravel filesystem disk + scheduled cleanup + failure notifications, all built in. Not itself a grilled trade-off (no real competing alternative was considered): the design decisions above are what this ADR settles; the package is simply the vehicle.

**Rationale:** Every decision above treats backups as a first-class, host-agnostic product feature rather than an artifact of whatever hosting `ADR-020`/`ADR-037` eventually finish provisioning — the right call given this system has real money-critical data today, in local dev, well before any droplet exists. The restore/UI split (decision 5 vs. decision 9) deliberately trades convenience for safety on the one action in this whole system with the largest possible blast radius; every other decision (scope, storage, retention, alerting, testing) follows this project's own already-established patterns (Image Gallery's disk abstraction, the `Schedule::call()` inert-until-cron convention, config-tunable thresholds, real-not-assumed verification) rather than inventing new ones.

**Consequence to track:**
- ~~`spatie/laravel-backup` needs to actually be installed and configured against this decision list at build time — nothing here is built yet.~~ Done, 2026-08-26 — see the build addendum above.
- ~~Decision 8's restore-test needs a throwaway database target; today that's sqlite/a local test DB..., but a real-MySQL restore-test... should be revisited once a real production DB shape is live, not assumed to behave identically to sqlite — `BackupRestoreTester`'s mysql code path is written but has never run against a real MySQL server.~~ **This flag was exactly right — see the 2026-09-14 incident addendum below.**
- Decision 3's local-disk default means backups today live only on whatever machine runs them — genuinely at risk until a real off-box disk (Spaces or otherwise) is configured post-`ADR-020`. Flag this as a real gap during the deployment session, not silently assumed solved by this ADR. **Still open as of 2026-09-14 — see the R2 grill in [[project_cloudflare_r2_storage_backlog]], which now explicitly folds this in.**
- Decision 6's retention numbers are pre-launch defaults — revisit once real order volume or real storage cost is known, same trigger discipline `ADR-020`'s own capacity analysis already established for compute/DB tier.
- This ADR does not change `ADR-020` decision #1's Droplet Backups add-on or `ADR-020` decision #2's Managed MySQL's own backup/PITR — both remain separately provisioned, complementary infra-level mechanisms once that ADR's build session happens.

**Incident + fix addendum, 2026-09-14 (`fix/backup-restore-test-gtid-privilege` → `staging`).** Founder checked `/middleware/backups` live and found every run since production go-live (2026-09-02) — 14/14 — recorded `status=failed`, `restore_test_passed=false`. Two compounding findings, root-caused against real production via SSH, not guessed:

1. **Restore-test itself, real root cause:** the dump archive was fine every time (real file, correct size) — only the automated restore-test step failed. `mysqldump` against the DigitalOcean Managed MySQL connection emits `SET @@SESSION.SQL_LOG_BIN=0` + `SET @@GLOBAL.GTID_PURGED=...` near the top of every dump whenever the source server has GTID enabled (which DO's managed offering does) and `spatie/db-dumper`'s `setGtidPurged` isn't explicitly turned off (default `'AUTO'`). Both statements need SUPER/SESSION_VARIABLES_ADMIN, a privilege DigitalOcean does not grant on managed-database users — so `BackupRestoreTester::testMysql()`'s plain `mysql ... < dump.sql` replay has failed on line 13 of every single production dump, unconditionally, since the day production went live. Confirms this ADR's own decision 8 flag above ("has never run against a real MySQL server") exactly. **Fix:** `backend/config/database.php`'s `mysql` connection gained `'dump' => ['mysql_gtid_purged' => 'OFF']` — `DbDumperFactory` already reads this key and passes `--set-gtid-purged=OFF` to `mysqldump`, which drops both lines from the dump entirely (the actual table data is unaffected). One-line config fix, no new dependency — the seam was already there, just never pointed away from the default.
2. **Why no one saw 12 days of failure alerts:** decision 7's "email every admin" was firing every time (`BackupFailureAlerter::alert()` was called correctly on every failed run) but landed nowhere — `config('mail.default')` is `log` in production (`MAIL_MAILER` was never provisioned), so Laravel's native `Mail::` facade was silently writing every alert to the log file instead of sending it. Blast radius check (repo-wide grep) confirmed this affects only `BackupFailedMail` — the only other real email path, Membership OTP, goes through `PlunkMailer` (a separate HTTP-based vendor, ADR-027's 2026-08-29 addendum), so customer-facing email was never affected. **Fix:** `BackupFailureAlerter` now sends through `PlunkMailer::send()` (already proven live) instead of `Mail::`, looping per active admin so one bad address can't swallow the rest. The now-fully-dead `App\Mail\BackupFailedMail` Mailable and its blade view were deleted (confirmed, repo-wide grep, this alerter was their only caller).
- Tests: **+3** new (`BackupFailureAlerterTest`: every active admin gets a real Plunk send attempt, an inactive admin doesn't, one recipient's send failure doesn't block the others, the critical log line always fires). Full backend suite **1846/1846**. Pint clean.
- ~~Not yet re-verified against a real production run~~ **Verified live, same day, 2026-09-14** — released `staging`→`main` (PR #199), founder flipped `BACKUP_DISK=r2_backups`, then a manual `php artisan app:run-backup` was triggered and polled to completion: `BackupRun#15` — `status=success`, `restore_test_passed=1`, no error, file confirmed to physically exist on the real `r2_backups` bucket. The first `success` in the table's entire history (1 of 15 rows ever) — every prior row, all the way back to go-live, was the GTID bug. Both this fix and ADR-095's backup-disk cutover proven correct in the same check.

### 2026-10-14 addendum — one restore path, real verification, killed runs close themselves (PRD §16 item 97)

**Context.** Every nightly run from 2026-10-01 (#31–#44) was `failed`: `ERROR 1044 Access denied for user 'pekangame_app' to database 'defaultdb_restore_test_…'`. ADR-117's switch to `pekangame_app` (2026-09-30) granted only `defaultdb.*`, and its live check ran `backup:run`, which skips the restore test. Under that error sat three more faults, all found against production and real MySQL, not guessed:

1. **Killed runs.** Runs #26–#30 (2026-09-26..30) died at the generic 60s worker timeout (`TimeoutExceededException` ×5 in `failed_jobs`; successful runs had already climbed from 38s to 50s). The job had no `failed()`, so each row stayed `running`, nobody was alerted, and the decrypted plaintext dump stayed in `backup-temp` (removed by hand 2026-10-08).
2. **View definers.** Two views (`llm_report_catalog`, `llm_report_membership_fees`) are owned by `doadmin` (made by 2026-09-12 migrations). Restoring a dump of them as any user without `SET_ANY_DEFINER` fails: `ERROR 1227`, reproduced on MySQL 8.4 as a non-super user. Same class as the 2026-09-14 GTID fault.
3. **Weak verification.** "Tables exist + `migrations` table complete" passes a dump cut short after the `migrations` table, with `orders`, `vouchers` and the rest missing. Proven locally: spatie's sqlite dumper drops every table past roughly the 50th (`sqlite3` dot-command argument limit when `exclude_tables` is set), and the old check would have passed it. Sqlite is local-only; the MySQL dumper uses `--ignore-table` and is not affected.

Also: the repo had no restore command at all, although decision 5 says restore is CLI-only. So the nightly test proved a path nobody would use in a real restore.

**Decision.**

1. **One restore path, `BackupRestorer`.** The nightly test (`BackupRestoreTester`) and a new operator command, `php artisan app:restore-backup {--run=|--path=|--file=} --database=`, both download, decrypt, extract, restore and verify through it. Each nightly pass therefore proves the disaster-restore path.
2. **Restore only into an existing, empty database.** The restorer refuses a target that has any table. That covers a fresh cluster (empty `defaultdb`) and a side-by-side recovery, and nothing can write over live data (decision 5's friction, kept by state, not by a flag or a name).
3. **`DEFINER` clauses are dropped on restore,** so the restoring user owns the views. Lines starting `INSERT ` are passed through untouched, so customer data is never rewritten.
4. **The DB password stays out of argv.** The `mysql` client reads a `0600` `--defaults-extra-file` that is deleted afterwards.
5. **Verification is real.** Every live table (minus the dump's `exclude_tables`) must come back, and every migration the codebase knows must be recorded as run. The migration check is read directly, not scraped from `migrate:status` output. `restore_test_details` now holds `table_count`, `missing_tables`, `migrations_ran` and `pending_migrations`.
6. **Timeouts sized for batch jobs.** `supervisor-backups` and `supervisor-price-sync` run on `redis-long` with a 300s timeout (retry_after 330s; producers unchanged, same Redis keys). `HorizonQueueCoverageTest` already guards timeout < retry_after.
7. **Killed runs close themselves.** `RunDatabaseBackupJob::failed()` marks the row `failed` and alerts. Each run first deletes `restore-extract-*` folders left by a killed run. This is safe only because `supervisor-backups` runs one job at a time; the operator command uses its own `restore-cli-` prefix, which the job never touches. The 5 stuck rows were closed by migration `2026_10_14_100000_fail_stuck_backup_runs`.
8. **Schedule moved 02:00 → 02:07,** off the minute that price sync and the `*/15` jobs start on, because the restore test now writes to the same database server.

**Rejected.**
- Restoring into a local MySQL on the app box. It would avoid the grant, but it would not test the managed server's behaviour (which is how the GTID fault was found). It also re-adds infra and RAM on the 4 GB box OpenWA shares.
- Recreating the two views as `pekangame_app`. That fixes today's dump, but the problem returns with the next user change.
- Excluding Pulse table data from the dump. MySQL 8.4's `mysqldump` has no `--ignore-table-data`, and excluding the tables drops their structure.

**Consequence to track.**
- 300s is a ceiling. A breach now fails loudly through `failed()`. `backup_runs` keeps each run's duration; revisit the timeout when a run passes ~150s.
- The grant in ADR-117's 2026-10-14 addendum must be in place before the first run on this code, or the nightly run keeps failing at "could not create".
- Local sqlite backups stay incomplete (spatie + `sqlite3` argument limit). The dev DB is not backed up anyway; the restore test now reports this truthfully.

### 2026-10-15 addendum — fixed throwaway database name

The MySQL restore test now always uses `<db>_restore_test` (prod: `defaultdb_restore_test`), not `<db>_restore_test_<time>`.

**Why:** prod's `partial_revokes = 1` makes a wildcard GRANT literal (ADR-117 2026-10-15 addendum), so the app user can only be granted one exact name.

**How it stays safe:**
- Each run drops that database before creating it, so a run killed mid-restore can't block the next one.
- Only one backup job runs at a time (`supervisor-backups`, maxProcesses 1).
- The operator's `app:restore-backup` targets a database the operator names, never this one.

### 2026-10-22 addendum — a second source (OpenWA), and encryption enforced (PRD §16 item 96)

**Context.**
- **OpenWA's data had no backup.** The OpenWA gateway keeps everything in SQLite on the droplet: `~/OpenWA/data/main.sqlite` (API keys, audit) and `openwa.sqlite` (sessions, messages, webhooks). Beside them sits `baileys/`: 12 MB and about 1,400 JSON files per session, which are the WhatsApp session keys. None of it was backed up. If the droplet were lost, both numbers would need a QR re-pair, and the webhook secret and API key would be gone. ADR-075 had pointed this gap at item 56, which never built it.
- **Decision 4 was never true in production.** It says every archive is encrypted. `BACKUP_ARCHIVE_PASSWORD` was never set on prod (checked 2026-10-22: absent from `.env`, and `config('backup.backup.password')` empty). spatie writes a plain zip in that case without a word, so every R2 archive since go-live is plaintext customer PII. The bucket is private, which is why nothing leaked, but the decision was not what ran.

Grilled with the founder on 2026-10-22 (questions Q1–Q9, every recommendation accepted).

**Decision.**

1. **One backup system, two sources.**
   - `backup_runs.source` is `database` or `openwa`; existing rows backfill to `database`.
   - Both sources start through `BackupRun::queue()`, from the schedule (`app:run-backup --source=`) or the admin's "Backup Now", which now takes a source.
   - `RunOpenWaBackupJob` mirrors `RunDatabaseBackupJob`: the same `backups` lane (one job at a time), the same `BackupFailureAlerter` email, the same `r2_backups` disk and the same admin page, with a source column, filter, a button per source, and a last-run card per source.
   - A failure in one source never touches the other's run. Dashboard and stats judge each source's latest run, so a failing source can't hide behind the other's newer success.
2. **OpenWA's own `scripts/backup.sh` makes the archive.** It takes a consistent SQLite snapshot (`sqlite3 .backup` inside a read transaction; the gateway's writes wait under a second) and knows every state path (plugins, `.env.generated`, `.api-key`). That stays correct across OpenWA upgrades, where our own copy of the layout would drift. Laravel adds OpenWA's `./.env`.
   - The contract is "exit 0 and exactly one new `openwa-backup-*.tar.gz` in `BACKUP_DIR`". Anything else fails the run loudly.
   - Both OpenWA scripts run under `env -i` with only `PATH`, `HOME` and their own variable. They read settings from the environment before `./.env`, and Laravel's dotenv puts every Laravel variable into the process environment, so a shared name would steer which files they read or write. A test proves the leak without `-i`.
3. **Encryption, both sources, fail-closed.**
   - The OpenWA tarball and `.env` go into one zip, each entry AES-256 with the same `BACKUP_ARCHIVE_PASSWORD`. Restore decrypts through `BackupRestorer`, as the database does.
   - In production, a run with no password fails (`BackupArchivePassword::require()`) instead of writing a plain archive. Local and CI may run unencrypted.
   - The founder keeps the password in a password manager **outside the droplet**. A droplet lost with its `.env` must not make every backup unreadable.
   - When the password is rotated, the old one is kept until every archive made with it has aged out.
   - Once the first encrypted database run passes its restore test, the plaintext archives already on R2 are deleted.
4. **The nightly restore test uses the disaster path.** The archive is downloaded from R2, decrypted, and restored by OpenWA's own `scripts/restore.sh` into a throwaway `OPENWA_DATA_DIR`. Every OpenWA state path resolves under that directory, and `restore.sh` refuses a live target anyway. Then it checks:
   - `PRAGMA integrity_check` is `ok` on both databases;
   - `api_keys` is not empty;
   - both configured sessions (`OPENWA_SESSION_ID`, `OPENWA_CS_SESSION_ID`) exist in `sessions` and have a `creds.json`;
   - every Baileys JSON file parses;
   - `.env` is in the archive.

   The results go to `restore_test_details`. On the day of a disaster, the operator runs `app:restore-openwa-backup --run=|--path=|--file= --to=<dir>`, which decrypts through the same `BackupRestorer::extractOpenWa()`, then runs OpenWA's `restore.sh`.
5. **Torn Baileys state is accepted and detected.** `backup.sh` copies `baileys/` while the gateway runs, so a file can be torn mid-write; the JSON check catches that, fails the run and emails the admins. A set of files that each parse but are inconsistent with one another can't be detected. The 14 daily copies cover it, and in the worst case both numbers are re-paired; the data and configuration still restore. Stopping the sessions for a consistent copy would take the bots down every night.
6. **Retention is a flat 14 days, pruned by our code.** Only the newest good copy of a WhatsApp session is worth restoring (session keys move on), and older copies would keep customer message text longer (PDPA). `OpenWaBackup::prune()` deletes `openwa/*.zip` older than 14 days, **only after a run passed its restore test**, so a string of failing nights never thins out the last good copies. spatie's `backup:clean` keeps handling the database folder only. An R2 lifecycle rule was rejected so that the rule lives in the repo and is tested.
7. **Schedule and tier.** The task is `openwa-backup`, daily at 19:37 UTC (03:37 MYT, the quietest hour), tier `CRITICAL`: a missed night turns `/api/health` red and UptimeRobot alerts. "Backup Now → OpenWA" comes before every OpenWA upgrade, replacing the hand-made tarball of 2026-10-22.
8. **`OPENWA_INSTALL_DIR` is required** (prod: `/home/forge/OpenWA`). If it is unset, or has no `scripts/backup.sh`, the run fails; it never skips quietly. If OpenWA ever moves to its own box (ADR-114), this fails loudly and the backup is redesigned there.

**Rejected.**
- A separate command with only a scheduler heartbeat. No history, no email, no admin view: a parallel half-system.
- Putting OpenWA's files into spatie's database zip. One failure would sink both, and retention and restore would be coupled.
- Our own PHP snapshot (`VACUUM INTO` and tar). It duplicates `backup.sh` and drifts when OpenWA adds state, which is how upstream's own old runbook came to back up the wrong file.

**Consequence to track.**
- `backup.sh`/`restore.sh` are an upstream contract. Each OpenWA upgrade: take "Backup Now → OpenWA" first, then confirm the next nightly run still passes.
- The OpenWA run shares the `backups` lane's 300 s timeout. Each script is capped at 120 s (`backup.openwa.script_timeout_seconds`). Today's 49 MB takes seconds. (Revised by the 2027-01-01 addendum.)
- Rollout order: the founder sets `BACKUP_ARCHIVE_PASSWORD` (kept in the password manager first) and `OPENWA_INSTALL_DIR` on Forge **before** this code reaches `main`. Otherwise the fail-closed guard fails that night's database backup.

### 2026-11-18 addendum — a backup restores every table ([ADR-144](./ADR-144-prod-db-capacity-and-telemetry-hygiene.md))

Decision 1's `exclude_tables` becomes `mysqldump --ignore-table`, which drops the table's structure too, so no backup held `player_validations` or `order_credentials`, and a real restore would have lacked both. Decision 8's test passed because it skipped them. ADR-144 decision 4: on MySQL a structure-only companion dump of the excluded tables rides in the same archive; `BackupRestorer` restores every dump in it; the restore test demands every live table and that each excluded table comes back empty. Older archives still restore, with a warning naming the tables they lack.

### 2026-12-20 addendum — one "Alert emails" list for every ops alert (revises decision 7's recipients)

**Context.** Decision 7 emails every admin. `BackupFailureAlerter` has since become the one path for every ops alert: supplier balance, backups, payments, accounting, seller optimizer, server, WhatsApp, Horizon, FX and security (account locked after wrong passwords or MFA codes). On production all three active admins are `super_admin`, so a role cannot pick the recipient. The founder (2026-12-20) wants every system alert at `business@pekangame.com` only.

**Decisions (founder, 2026-12-20).**
1. **Settings → Store "Alert emails"** (`platform_settings.ops_alert_emails`, a list of up to 10 addresses, stored lowercase): every `BackupFailureAlerter` alert goes to that list, security alerts included.
2. **Empty means every active admin**, today's behaviour. An alert is never sent to nobody, and a deployment before the list is filled changes nothing.
3. **Saving needs MFA step-up** (`PUT /api/settings/alert-emails`, `mfa.stepup`), like the Customer Login Policy: this list decides who hears every security alert. The Platform form cannot change it. No email is sent when the list changes (founder: step-up is enough).
4. Customer, affiliate and reseller emails are not affected: none of them goes through `BackupFailureAlerter`.

**Consequence to track.** The other two admins no longer hear that their own account was locked; they find out at their next sign-in.

### 2027-01-01 addendum — the OpenWA backup gets its own time limit, and its growth is stopped at the source

**Status:** Accepted, 2027-01-01. Agreed with the founder in Malay.

**What happened.** Run #197 (2026-12-31 19:37 UTC) was killed at 300 s, after its upload and before its restore test. The archive had grown from 443 MB (161 s, 2 December) to 747 MB (263 s, 30 December). `openwa.sqlite` is 1.1 GB, about 1,034 MB of it WhatsApp media stored inside the messages; text is under 2 MB. The 2026-10-14 addendum said to revisit the limit past about 150 s, but nothing checked it.

**Decision.**
1. **The `backups` lane gets its own connection, `redis-backups`** (timeout 900 s, retry_after 930 s). Price sync, combo orders and the CS assistant stay on `redis-long` at 300/330 s. The database backup pins its own 300 s. Each OpenWA script is capped at 300 s, not 120 s.
2. **A passing run over 600 s emails a warning.** It says to find the growth first. The limit is not raised again without that.
3. **Inbound media is no longer stored: `MEDIA_DOWNLOAD_ENABLED=false` in OpenWA.** This is the fix for the cause; decisions 1 and 2 only make room. Our code reads no inbound media, and the founder confirmed that staff read customer chats on the phone, not in OpenWA's dashboard. The message and its caption are still stored, and media we send is unaffected. `MEDIA_DOWNLOAD_MAX_BYTES` is not used for this: it also caps what we send. It is a production setting, applied with the founder's go-ahead once a backup has passed.
4. **Media already stored leaves with `MESSAGE_RETENTION_DAYS=90`.** SQLite reuses the freed space but the file does not shrink without a `VACUUM`.

**Consequence to track.** The next OpenWA run passes its restore test. After decision 3, the archive stops growing.
