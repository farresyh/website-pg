# ADR-155: Admin MCP server — read-only admin data for the founder's AI agents, OAuth through the admin login, super_admin only

> **Standing (2026-12-25):** In force. Extends [ADR-087](./ADR-087-admin-reports-llm-assistant.md) (its read-only views and `report_assistant` credential become one tool of several, and the views widen), uses [ADR-121](./ADR-121-admin-mfa-and-session-login.md)'s admin login and MFA, and takes up the Laravel-side MCP that [ADR-136](./ADR-136-customer-support-assistant.md) decision 20 left as a later option.

**Status:** Accepted, 2026-12-18. Asked for by the founder in Malay: give the founder's own agents (mainly the Claude app, through "Add custom connector") a view of what the admin panel knows. Grilled the same day, Q1–Q18; every recommendation below was agreed, Q4 after a clarification and Q16 left to the build. Then stress-tested against the code before any build (the founder asked): findings S1–S14 changed decisions 2, 9, 10, 11, 12 and added 17–19 (Q19–Q21 agreed).

## Context

- ADR-087 gave the in-panel Report Assistant curated read-only views (`llm_report_orders`, `llm_report_catalog`, `llm_report_membership_fees`), a `SELECT`-only MySQL user (`report_assistant`, set on prod), `SqlGuard` and a 90-day query log. Those views cover sales, cost and catalog only, and have not grown with the admin panel (suppliers, price sync, the seller optimizer, accounting, campaigns, the CS assistant).
- The founder's agents run outside our servers. The Claude app reaches a remote MCP server from Anthropic's cloud, not from the founder's device, and supports OAuth for custom connectors.
- `laravel/mcp` (v1.4, Laravel 13) serves MCP over HTTP and does OAuth 2.1 through Laravel Passport (`Mcp::oauthRoutes()`: discovery, dynamic client registration, one `mcp:use` scope). Passport is not installed.
- The admin signs in with a cookie session on `api.pekangame.space` (ADR-121; `SESSION_DOMAIN` unset, so the cookie is that host's). A browser signed in to the admin panel therefore sends its session to an authorize page on the same host.
- Cloudflare sits in front of `api.`; its bot checks can stop a call from Anthropic's cloud, as they stop our server at Digiflazz (ADR-146 2026-12-10 addendum).

## Decision

**A. Who can connect**
1. **OAuth 2.1 only**, through Passport and `laravel/mcp`, at `https://api.pekangame.space/mcp`. No personal access token: one way in (Q10).
2. **The login is the admin panel's own** (Q1). The authorize page sits on `api.` and reads the admin session (`web` guard). Without one it sends the browser to `admin.pekangame.space/login` with a return address, which the login page follows only when it is exactly `https://api.pekangame.space/oauth/authorize` (no open redirect, S10), and back after sign-in and MFA. The OAuth pages carry the admin session's 7-day limit (`admin.session`, ADR-121), answered with a redirect to that login rather than JSON (S3).
3. **Only an active `super_admin` with MFA on can allow**, and Allow takes a fresh TOTP code or a single-use recovery code (`AdminMfa::verify`, the step-up rule of ADR-121) (Q2, Q21), checked on the approve request itself. The Allow page shows on every connection: Passport's skip for a client allowed before is turned off (S4). Every other account sees a refusal.
4. **Every MCP call checks again** that the token's admin is active and `super_admin` (Q3). A demoted or deactivated admin's agents stop at once.
5. **Access token 1 hour, refresh token 30 days** (Q4). The client renews the hour by itself; after 30 days, or a revoke, the founder signs in and allows again.
6. **Dynamic client registration is open and rate-limited** (Q8): the lock is the super_admin sign-in and Allow. A registered client never allowed is deleted after a day.
7. **Connected agents** in Admin → Settings lists each allowed client with when it was allowed and last used, with Revoke (Q3).

**B. What it can see**
8. **Read-only.** No tool writes anything; an action (resend, voucher, price) stays in the admin panel. An agent may later propose, and an admin approve in the panel (ADR-136's pattern), under its own ADR.
9. **Customer contact is always masked** (`ContactMask`), in every tool and in the SQL views (Q5). The existing `llm_report_orders` view had raw `customer_email` and `customer_phone` (S1); it now carries masked forms plus `customer_key`, a stable hash for counting and repeat customers, so the in-panel Report Assistant (Gemini) gets the masked forms too: one view set, one rule (Q19). An order is found by its number.
10. **Never exposed, in any tool or view:** credentials and keys (`payment_gateways`, `suppliers.api_config`, API keys, tokens, `mfa_*`, passwords), a customer's game login (`order_credentials`, and a login order's `player_id`, shown only as `Order::publicPlayerLabel()`, S2), bank details, KYC documents, and **text a customer wrote** (customer names, order notes, CS chats and drafts) (S5, Q20). A test walks every tool's output and every view's columns for them.
11. **Two kinds of tool** (Q7):
    - **Typed tools** that call the services the admin panel calls, never a controller (S6; the health checks move to one service shared with `/api/health`), so an answer and the panel show the same number. A list returns at most 100 rows with paging (S14): sales and profit for a period, the dashboard briefing, an order by number, orders needing attention, supplier balances and buffers, price sync status and Off at supplier, seller optimizer runs, payment methods and unsettled payouts, the accounting overview of closed months, campaigns, membership, reseller and affiliate balances, system health.
    - **One SQL tool** over widened `llm_*` views (decision 12), through `report_assistant` and `SqlGuard`: `SELECT` only, at most 500 rows, 10 seconds (Q16).
12. **The view pool widens** (Q6) with the areas above that are tables rather than service answers (supplier products and price changes, seller decisions, vouchers, campaigns, membership, reseller wallet and affiliate ledger summaries), all in one migration so the founder grants `report_assistant` once (S13). CS drafts are left out (decision 10).

**C. Operations**
13. **Every call is logged** (admin, client, tool, arguments, row count, time) and kept 90 days, like ADR-087 (Q9).
14. **A switch in Settings turns MCP off**; off, every call is refused and the authorize page says so (Q9).
15. **Prod prerequisites, the founder's:** Passport's key pair in the prod `.env` (`PASSPORT_PRIVATE_KEY`, `PASSPORT_PUBLIC_KEY`) (Q13); a Cloudflare rule that skips bot checks for `/mcp`, `/oauth/*` and `/.well-known/oauth-*` only, set through the founder's Chrome with the founder's go-ahead on the exact rule (Q14); the `report_assistant` grants on each new view.
16. **One branch, one PR** (Q18); the Claude app's connection is proven early in the build, before the full tool set.
17. **Housekeeping is scheduled** (S7) in `TaskSchedule`: a registered client never allowed is deleted after a day, expired and revoked tokens are purged, `mcp_calls` past 90 days pruned.
18. **A test pins the routes** `/mcp`, `/oauth/*` and `/.well-known/oauth-*` (S8): prod caches routes, and `routes/ai.php` must be in that cache.
19. **Redirect URIs are limited** to Claude's own callbacks (`https://claude.ai`, `https://claude.com`) and `localhost` for Claude Code (`MCP_REDIRECT_DOMAINS`), so no other app can finish an authorization even with the founder's sign-in.

## Rationale

- OAuth through the existing login keeps one door, with its MFA, lockout and rate limits; a second login page or a pasted token would be a second door to guard.
- Read-only bounds what an agent can do *here*, not what it does with its other connectors (the founder's Claude also has Gmail, Drive and Repliz). Text a customer wrote could carry instructions (prompt injection) that try to send our data elsewhere. So such text is not served at all (decision 10), and what is served is masked.
- Typed tools over the same services keep one truth; the SQL tool keeps the freedom the founder asked for without raw tables.
- Masking always, not on request: the data leaves for an AI vendor, and the full contact stays one click away in the panel.

## Consequence to track

- The first connection from the Claude app passes Cloudflare and the Allow page.
- A business rule change that a view repeats (for example Net Sales, ADR-087's parity test) now has more views to keep in step; each new view gets a parity test against its service where one exists.
- Passport adds `oauth_*` tables and keys; a lost key pair signs every agent out, and nothing else.

### 2026-12-25 addendum — no Cloudflare rule is needed

Decision 15 planned a rule that skips bot checks for `/mcp`, `/oauth/*` and `/.well-known/oauth-*`. At the switch-on on 2026-12-18 the Claude app connected through Cloudflare as it stood, so no rule was made. Fewer exceptions is safer: add the rule only if a call is refused by Cloudflare.
