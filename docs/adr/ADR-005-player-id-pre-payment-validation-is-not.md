# ADR-005 (D5): Player-ID pre-payment validation is not universal

> **Standing (2026-12-01):** In force — MLBB chain isan → UniPlay → Synostore, Redx out of it (2026-11-16 and 2026-12-01 addenda); an invalid answer is confirmed by the next provider, and a confirmed invalid ends the chain (2026-11-25 and 2026-12-01 addenda). Build and live status: [`prd.md` §15](../prd.md). The text below is a dated record; a later addendum in this file overrides earlier text, including the **Status** line.

**Status:** Accepted — 2026-07-23

**Decision:** The order flow must support two paths: validate-before-payment where the supplier/game supports a dedicated validation endpoint, and payment-then-validate-at-order-time as a fallback where it doesn't.

**Rationale:** Confirmed via direct research on real supplier APIs that dedicated validate-ID endpoints are typically only available for specific games (e.g. MLBB), not universally offered by every supplier for every game. This cannot be engineered around — for suppliers without pre-validation, "customer pays, then player ID turns out invalid" is a real scenario that must be handled by policy (ADR-004's voucher-only refund), not assumed away by code.

**Addendum, 2026-07-25 — Gamevion re-confirmed against the live spec, and a related gap surfaced:** re-checked directly against `docs.gamevion.com/gamevion-api` (v1.0.10, fetched live, not recalled from memory) in response to a founder question. Gamevion's entire API surface is exactly 4 endpoints — `check-balance`, `product`, `order`, `check-status` — **zero validation endpoints, for any game, not just "not universal."** `GamevionAdapter::validatePlayer()` throwing `ValidationNotSupportedException` unconditionally is confirmed correct, not a stale assumption.

The same check surfaced a related, previously-undocumented gap: `POST /api/order`'s `data` field is a single opaque **string** (e.g. `"123456|1234"`) — Gamevion's API has no concept of structured per-product input fields either (no schema telling us "this game needs player_id + server_id, this one needs only player_id"). That knowledge has to live entirely on our side. The schema already has a home for it (`Game.validation_rules`, JSON — see `prd.md` §8), but no admin UI to populate it and no `CheckoutService`/`OrderFulfillmentService` logic yet to assemble the `data` string from it. Not built as of this addendum — tracked in `prd.md` §14's NEXT SESSION pointer.

**Addendum, 2026-07-25 (new session) — independent third-party MLBB player-ID validators, built:** since Gamevion itself has zero validation endpoints (confirmed above), the founder separately researched **unofficial, reverse-engineered validate-ID endpoints from three existing MLBB top-up storefronts** — AcidGameShop, Nexone.ph, and MooGold — none of which are Gamevion or any of our own suppliers; this is a wholly independent signal source, not a supplier capability. All three were live-tested (valid and invalid cases) with a real MLBB Malaysia account before any code was written:

- **AcidGameShop** (`POST /api/validate-mlbb`) — cleanest: stateless JSON in/out, `400` + `{"error":...}` on invalid.
- **Nexone.ph** (`POST /pages/get_check_id`) — session-bound: requires first `GET /idchecker` to scrape a one-time `checkToken` tied to that request's cookies, replayed on the actual check. Always returns HTTP `200`; validity is `success: true/false` in the body.
- **MooGold** (a WooCommerce `id-validation-new` plugin endpoint) — most fragile: no structured fields, everything in a free-text `message` string; confirmed live that `icon` stays `"success"` even on a confirmed-invalid ID (`status` is the only real validity flag) and that the `Country` line is sometimes absent even for the identical valid account on a repeat call.

**Decision:** a fallback chain, priority **AcidGameShop → Nexone.ph → MooGold** (founder's own reliability ranking), each behind a common `PlayerValidator` interface (`app/Services/PlayerValidation/`) normalizing to `{valid, nickname, countryCode, provider}` — same normalizer discipline as `SupplierAdapter`/`SupplierResponse` (ADAPT-2). Country is canonicalized by **decoding the flag emoji into its ISO alpha-2 code algorithmically** (a flag emoji is exactly two Unicode Regional Indicator Symbols, one per letter) rather than a country-name lookup table, since it's the one signal both AcidGameShop and Nexone carry consistently; MooGold carries neither reliably, so `countryCode` normalizes to `null` there — a real, distinct "region unknown" outcome, never conflated with "invalid".

**Founder correction, same session — validator is a first-class admin entity, not a string tag:** the first cut put a raw, free-typed `validator_key` string directly on `Game`/`player_region_mappings`. The founder caught the real gap this leaves: nothing stops an admin typing a key with no real backend implementation, and nothing surfaces whether a configured key is actually working. Restructured to a real `PlayerValidatorProfile` model (`player_validator_profiles` table — `name`, `key`, `last_tested_at`, `last_test_result`), with `key` constrained (`Rule::in`) to `PlayerValidatorRegistry::AVAILABLE_KEYS` — the finite set of keys with a real container binding — so a profile can never be created pointing at nothing. A live **"Test this validator"** action (admin supplies a real Player ID/Server ID) runs the actual chain and reports `UnsupportedPlayerValidatorException` (key not bound at all) vs. a genuine result — proving the validator is plugged in, not just configured. `player_region_mappings` (MUI-5's "region-based game routing rules" — which of our own Game rows a given country must buy from, since no provider knows our catalog) now nests under `player_validator_profile_id`, not a loose string, and `games.player_validator_profile_id`/`player_validator_enabled` (nullable FK + kill-switch) replace the original string field. Built and shipped: the middleware Validators screen (MUI-5), the `PlayerValidator` chain + registry, all schema, 33+ tests.

**Addendum, 2026-07-26 (new session) — toggle, public endpoint, and storefront flow all built and live-verified:** the three items this addendum previously flagged as "not yet built" are now two-thirds done. `/admin/games` gained the "Requires Player Validation" toggle (profile picker + on/off, writing `player_validator_profile_id`/`player_validator_enabled` — `UpdateGameRequest` previously silently dropped both fields even if sent). `POST /api/games/{game}/validate-player` (public, no auth, per ADR-011) resolves the profile, runs the chain, maps country against `player_region_mappings`, and returns one of `invalid`/`region_unknown`/`wrong_region`/`valid` — the first thing that ever writes a `player_validations` row. The storefront (`storefront/`, scaffolded this same session — see ADR-009's own addendum) wires this into `/order/[slug]`'s wizard Step 1. **Still not built**: `CheckoutController` server-side enforcement — the storefront gates its own "Proceed to Payment" client-side, but nothing re-checks `player_validations` on the actual `POST /api/checkout` call yet, so a direct API call still bypasses it. See `prd.md` §14's newest NEXT SESSION pointer.

**Still separate, still unconfirmed:** this new validator layer answers "is this MLBB account's region known" — it does **not** resolve Gamevion's own still-open question (this ADR's first addendum, and ADR-006's newest addendum) of how an invalid player/server ID actually surfaces when Gamevion processes a real order. The two are unrelated mechanisms; don't conflate a "yes" on one as progress on the other.

**Addendum, 2026-07-27 — `CheckoutController` server-side enforcement built, closing the bypass flagged above:** surfaced by a full project audit as a real, exploitable gap — `POST /api/checkout` never checked `player_validations` at all, so any direct API call (skipping `POST /api/games/{game}/validate-player` entirely) reached a real Xendit charge and a real Gamevion order on an unconfirmed Player ID. Given ADR-004's no-cash-refund policy, the only resolution for a resulting misdelivery is retry or voucher — this made the bypass a genuine money/dispute risk, not just a spec gap.

`CheckoutController::assertPlayerIdIsValidated()` now runs whenever `game.player_validator_enabled` is true: it requires a `player_validations` row matching the exact `game_id`/`player_id`/`server_id` tuple, `status='valid'`, within a rolling window (`services.player_validation.checkout_window_minutes`, default 30, env `PLAYER_VALIDATION_CHECKOUT_WINDOW_MINUTES`) — otherwise rejects with a `422` on `player_id` before any Order/payment is created. Deliberately matched on the data tuple, not a per-session/per-request token: guest checkout (this ADR, ADR-011) has no session to bind a token to, and founder confirmed data-tuple matching is sufficient — it closes "checkout with an ID that was never validated," which is the actual risk, without adding a token-issuance mechanism to solve a session-binding problem this architecture doesn't have. 6 new tests in `CheckoutControllerTest` (expired validation, wrong player_id, wrong status, matching server_id); full suite 367 tests, all green.

### 2026-10-16 addendum — MLBB chain is now RedxGame → MooGold; AcidGameShop and Nexone removed

**Context.** Found 2026-10-16 while checking the validators (read-only, prod):
- **AcidGameShop** rebuilt its site. `POST /api/validate-mlbb` now returns the new SPA's HTML (HTTP 200, `text/html`), after returning 502 on 2026-10-10. Its new "Check Region ML" page calls an API whose code is deliberately obfuscated, behind a token step. We did not reverse it: a provider that actively hides its endpoint will break again.
- **Nexone**'s `/idchecker` token page returns 403 since 2026-10-10.
- **MooGold** still answers, ID and nickname correct, but with no country, as recorded in the 2026-07-25 addendum (re-tested on prod with an ID AcidGameShop had mapped to `MY`: `valid`, `countryCode` null).
- So every MLBB validation since 2026-10-10 that reached a provider ended `region_unknown` or `invalid`, and `region_unknown` blocks checkout. No customer was hit, because all payment methods have been off since 2026-10-07; it was a launch blocker.

**Replacement found:** RedxGame's public ID checker (`redxgame.com/tools`, a Laravel + Inertia app behind Cloudflare). Its page calls `POST /tools/check` with `{"game":"mobile-legends","inputs":{"user_id","server_id"}}`, a session cookie and the page's CSRF token. The JS is plain, with no captcha. Answers `{"status":true,"nickname","region":"<English country name>"}` or `{"status":false,"message":"Couldn't verify that ID…"}`. Tested 2026-10-16 with the founder's real accounts: Malaysia, Indonesia, Russia, Brazil, Turkey and South Korea all came back with the right region, the same on repeat calls. About 1.5–2 s cold, about 0.15 s on a repeat (Redx caches); reachable from the prod box (DigitalOcean IP), not challenged by Cloudflare. It also lists checkers for Free Fire, Genshin, Honkai: Star Rail, ZZZ, Roblox, Valorant, AOV and others (not built, see below).

**Decision:**
1. **The MLBB chain is RedxGame → MooGold.** `AcidGameShopValidator`, `NexoneValidator`, their config and tests are deleted, not kept as dead fallbacks.
2. **Redx's session is cached and reused** (`player-validator:redxgame:session`, 60-minute TTL, under Laravel's default 120-minute session lifetime). A check is one request; a cold cache adds one `GET` of the checker page. A cached session that is rejected (419, or the HTML redirect Redx sends instead of JSON) is renewed once and the check retried; a freshly started session that is rejected is not retried, and the cache is cleared.
3. **`status: false` is never trusted as "invalid"** (founder's call, 2026-10-16). Redx gives the same message for a wrong ID and for a failure on its own side. It is thrown as `ProviderUnavailableException`, so MooGold decides: MooGold invalid → `invalid`; MooGold valid → `region_unknown` (contact support). A genuinely wrong ID therefore costs two provider calls (about 4 s, measured).
4. **Country names map to ISO codes with ICU, not a hand-kept table.** `CountryCodeDecoder::fromCountryName()` takes candidate codes from the timezone database (current codes only; walking AA..ZZ would map "Myanmar" to the retired `BU`, "Germany" to `DD`), names them with `Locale::getDisplayRegion(…, 'en')`, ignores case and ICU's parenthetical ("Myanmar (Burma)"). One alias so far: `Turkey` → `TR` (ICU says "Türkiye"). An unknown name is `null`, so `region_unknown`, never a guess, and logs `RedxGame region not mapped to a country code` with the name so an alias can be added. `fromFlagEmoji()` is removed (only the two dead providers used it).
5. **Redx timeout 5 s** (was 8 s for AcidGameShop), so MooGold still starts inside `MlbbPlayerValidator`'s 8 s deadline when Redx times out.
6. Nothing else changes: the `mlbb` profile, the 22 country → game mappings in `/middleware/validators` (keyed by ISO code), `PlayerValidationController`'s states, checkout enforcement and the reseller bot's `.checkid` all go through the same registry binding.

**Rationale:** Redx is the only checker found that returns a region, has an unobfuscated public call, and answers fast from the prod box. Keeping MooGold behind it keeps ID + nickname checks working when Redx is down, at the cost of `region_unknown` (blocked checkout) rather than a wrong-region delivery.

**Consequence to track:**
- Redx is unofficial and can change or block us like AcidGameShop did. Signs: the chain's `Player validator provider unavailable, falling back` warnings for `RedxGameValidator`, and `player_validations.provider = 'moogold'` rows replacing `redxgame`.
- Its rate limit is unknown (no rate-limit headers; not load-tested, deliberately). A checkout burst is softened by Redx's own cache and our 30-minute `player_validations` checkout window, not by anything we control.
- A `RedxGame region not mapped` log line means a spelling to add to `CountryCodeDecoder::ALIASES`.
- Other games' checkers on Redx: not built. Each needs its own validator profile, its own inputs and a decision on what "region" means for that game.

### 2026-10-16 second addendum — Free Fire validator (`freefire` key), RedxGame only

**Context.** Redx's checker list (`/tools`) overlaps our catalogue on Free Fire (6 region games), Valorant (5), Genshin, Honkai: Star Rail and Zenless Zone Zero. Free Fire's checker takes a Player ID only and answers like MLBB's. Tested with the founder's real accounts 2026-10-16: Indonesia → "Indonesia", Thailand → "Thailand", Singapore → "Singapore", **Malaysia → "Singapore"**. Redx reports the Garena server, and Malaysian and Singaporean accounts share the one labelled Singapore. Valorant, Genshin, HSR and ZZZ answer differently (a store-region verdict, or a game server rather than a country) and are not covered here.

**Decision:**
1. **New validator key `freefire`** in `PlayerValidatorRegistry::AVAILABLE_KEYS`, bound to `RedxGameValidator(game: 'free-fire')`. The admin creates the profile and sets every country → game mapping in `/middleware/validators`, as for MLBB.
2. **No MY/SG split in code.** The founder deactivates Free Fire Singapore (dearer than Free Fire Malaysia) and maps `SG` → Free Fire Malaysia, other countries to Free Fire Global, so the existing one-country-one-game mapping holds unchanged.
3. **RedxGame alone, no fallback** (MooGold's checker is MLBB-only). So `status: false` is an **invalid ID** for Free Fire, which the customer can correct, not `region_unknown` (founder's call, 2026-10-16). Redx unreachable (timeout, 5xx, rejected session) still throws, giving `region_unknown`.
4. `RedxGameValidator` takes the Redx game slug and sends `server_id` only when there is one. All games share the one cached Redx session.
5. Invariant test: every key in `AVAILABLE_KEYS` resolves to a bound validator.

**Consequence to track:**
- With validation on, a Redx outage blocks every Free Fire checkout. The kill switch is the per-game "Requires Player Validation" toggle on `/admin/games`; turning it off restores today's validate-at-order-time behaviour.
- Philippines' spelling is untested (expected "Philippines"); a `RedxGame region not mapped` log line says otherwise.
- If Free Fire Singapore is ever reactivated, `SG` can map to only one game: the mapping model would need a region accepted by several games.

### 2026-10-16 third addendum — Genshin, Honkai: Star Rail, Zenless Zone Zero: the UID's server must be the chosen zone

**Context.** Redx's Genshin, HSR and ZZZ checkers take a UID only and answer the UID's **game server**, not a country: "Asia", "Americas", "Europe", "China" (tested 2026-10-16 with the founder's Asia UIDs and one public UID per server range). Our three games are one game each, with the customer picking a zone from `zone_options` (`Asia`/`America`/`Europe`), the value the supplier takes in the order (`uid|America`; the supplier rejects "Americas", founder). So the country → game mapping in `/middleware/validators` (2-letter ISO codes) doesn't apply: what can go wrong is the zone.

**Decision** (founder's calls, 2026-10-16):
1. **Validator keys `genshin`, `hsr`, `zzz`**, each `RedxGameValidator(regionIsServer: true)`. Redx's label is translated to our zone value in code (`Asia`→`Asia`, `Americas`→`America`, `Europe`→`Europe`); any other label (China, TW/HK/MO) has no zone. `PlayerValidationResult` carries `server` (Redx's label) and `zone` (ours) instead of a country.
2. **One rule, `ZoneCheck`, applied by the storefront endpoint and the reseller bot** (`.checkid` and the `.order` pre-check): valid only when the UID's zone is the chosen zone and in this game's `zone_options`; otherwise the new state **`wrong_zone`**, recorded in `player_validations` like the others, so checkout's "recent `valid` row" rule blocks it.
3. **Storefront:** `wrong_zone` shows "This UID is on the Asia server, not America." with a **"Switch to Asia"** button that picks that zone and verifies again; a server we don't sell shows "…which this store doesn't sell." and blocks. The response gains `server` and `zone` (the zone to switch to, null when none).
4. Redx `status:false` = invalid ID (no second provider), as for Free Fire.
5. **Timeout 10 s for every Redx-only game** (Free Fire included, `redxgame.standalone_timeout`): an unknown UID took 6.6 s on Redx's first lookup, so 5 s turned a typo into "contact support". MLBB keeps 5 s so MooGold fits its 8 s chain deadline.
6. Admin: create the profile (key from the dropdown) and turn on the game's toggle. No country mappings for these three.

**Consequence to track:**
- If Redx renames a server, every customer on it gets "doesn't sell" (blocked, never a wrong-zone order); the log line `RedxGame server not sold` shows the new label for `SERVER_ZONES`.
- Valorant is not built: Redx answered "Malaysia" for MY accounts, and its other-region behaviour is unknown without a non-MY Riot ID.

### 2026-10-28 addendum — MLBB chain is now RedxGame → UniPlay; MooGold removed

**Context:** On 2026-10-28 Redx answered HTTP 503 ("This checker is temporarily unavailable") for Mobile Legends only (Free Fire and Genshin still worked, same session handshake), so MLBB checkout leaned on MooGold alone. The founder chose to drop MooGold (a free-text `message` parse, shape not consistent even for one account) and use UniPlay's checker (`uniplay.id/cek-region`) as the fallback. The founder checked it in a browser: `{status: true, nickname, region: 'MY', user_id, server}`.

**Decision:**
1. `MlbbPlayerValidator` chain = `RedxGameValidator` → `UniplayValidator`. `MoogoldValidator`, its test and the `moogold` config are deleted. Old `player_validations` rows with `provider = moogold` are history and stay.
2. `UniplayValidator` posts `user_id` + `server_id` (form) to `/ajax/check-region.php`. The endpoint needs a Basic `Authorization` header that UniPlay's page embeds for every visitor; the validator reads it from the page, caches it 1 hour (`player-validator:uniplay:token`) and re-reads it once on 401/403. Nothing goes in `.env`.
3. It is last in the chain, so `status: false` = an invalid ID (`PlayerValidationResult::invalid('uniplay')`); transport error, 5xx, or a page without a token = `ProviderUnavailableException`. `region` is already an ISO alpha-2 code and feeds `player_region_mappings` as before.

**Consequence to track:** Unofficial like Redx; UniPlay can change the page or token scheme (then the chain is Redx alone and MLBB checkout fails when Redx does). The code was verified against fakes only; the live call was checked by the founder in a browser, not from our server (the first post-deploy MLBB validation is the real test; check `player_validations.provider`).

### 2026-11-16 addendum — MLBB chain is now isan → UniPlay; RedxGame leaves it

**Context:** RedxGame's Cloudflare has answered 403 to our server since about 2026-11-06 (PRD §16 item 186), and RedxGame gives official access only to its own resellers, buying at its prices. On 2026-11-15/16 UniPlay's checker page also answered HTTP 503 (prod log: 2 fallbacks on 2026-11-15, 12 on 2026-11-16, "checker page returned HTTP 503 without a token"; `curl` from the prod box 2026-11-16: 503). So MLBB, the main game, had no working provider: checks ended `region_unknown` and the customer was sent to support. The founder chose isan's MLBB lookup (`mlbb-api.isan.eu.org/find`, the endpoint behind the open-source `ihsangan/valid` API) first, UniPlay kept behind it for when it recovers, and Redx out of the MLBB chain. Getting past Redx's block (browser headers, proxies) stays ruled out.

Checked from the prod box, 2026-11-16: a known ID (the API's own README sample) answered 200 `{success: true, name, countryCode: "ID", countryName}` in 0.13 s; a made-up ID answered 404 `{success: false, message: "Not found"}`. The wrapper `api.isan.eu.org/nickname/ml` crashes on an unknown ID (HTTP 500, Cloudflare 1101), so the direct endpoint is used. It does not report first-top-up bonus status.

**Decision:**
1. `MlbbPlayerValidator` chain = `IsanMlbbValidator` → `UniplayValidator`, for checkout, the reseller bot and the public Game ID Checker (`player-validator.public.mlbb` shares the chain, ADR-123). Redx stays the only provider for Free Fire, Genshin, HSR and ZZZ, always in its standalone mode; its MLBB-chain `timeout` config is removed.
2. `IsanMlbbValidator` sends `GET /find?id=&zone=`. Only a 404 whose body says `success: false` is an invalid ID (`PlayerValidationResult::invalid('isan')`); a found player needs `success: true` and a non-empty `name`. Anything else (WAF page, 429, 5xx, timeout, an unexpected body) is `ProviderUnavailableException`, so UniPlay decides. A missing zone is an invalid ID without a call. `countryCode` (ISO alpha-2) feeds `player_region_mappings` as before. Timeout 5 s, so UniPlay still starts inside the chain's 8 s deadline. Nothing goes in `.env`.
3. UniPlay is unchanged and still last (`status: false` = invalid).

**Consequence to track:**
- isan is unofficial and run by one developer, on Vercel behind a WAF its own code warns about ("many requests in a short time can trigger the WAF"); no key, no SLA. While UniPlay is down it is MLBB's only working provider; the kill switch is the per-game "Requires Player Validation" toggle on `/admin/games`.
- A Malaysian ID was not tested live (only the README's Indonesian sample); the first post-deploy MLBB checks are the real test: `player_validations.provider = isan` with `country_code = MY`.
- If isan's upstream ever answers its "Not found" for every ID, valid customers would be told their ID is wrong rather than sent to support. A sudden run of `invalid` rows with `provider = isan` is the sign.

### 2026-11-25 addendum — an invalid answer is confirmed by the next provider

**Context:** The 2026-11-16 addendum's last consequence happened. From about 2026-11-24 15:24 UTC isan answered 404 `{success: false, message: "Not found"}` for every MLBB ID, from the prod box and from outside it (4 IDs found earlier that day were all "Not found" at about 16:40 UTC). The chain took that as final, so UniPlay was never asked: every MLBB check was `invalid` and checkout, which needs a recent `valid` row, was blocked. The last MLBB order was 2026-11-24 12:45 UTC. UniPlay, tested from the prod box in the same hour, answered all 5 recent valid MY IDs correctly (MY, nickname, ~0.25 s) and rejected a made-up ID (~1.2 s).

**Decision:**
1. In `MlbbPlayerValidator`, an invalid answer from any provider but the last is no longer final: the next provider is asked, and its answer wins. The invalid answer stands only when no later provider can answer (every one unavailable, or the chain's 8 s deadline passed).
2. Providers are unchanged: isan still reports its explicit "Not found" as invalid, and UniPlay stays last. The rule lives in the chain so a future provider gets it too. Checkout, the reseller bot and the public Game ID Checker share the chain, so all three are covered.

**Rationale:** isan and UniPlay are both unofficial, with no SLA. A provider failing as a plausible "Not found" can't be told apart from a real typo by its response alone, and the cost of trusting it is a blocked sale with a misleading "your ID is wrong". A second opinion costs one UniPlay call (~1.2 s) only on an ID isan rejects.

**Consequence to track:**
- isan recovered by itself: the last wrong "invalid" was 16:30 UTC and its first valid answer after the release came at 17:25 UTC, so the outage lasted about one to two hours. Released via #853 (17:19 UTC). If isan breaks this way again, every MLBB check takes isan's ~0.1 s plus UniPlay's answer; if it never recovers, it can be dropped from the chain.
- A genuinely wrong ID now waits for UniPlay too, so a UniPlay outage makes a real typo show isan's invalid answer, as before.

### 2026-12-01 addendum — Synostore is the third MLBB provider; a confirmed invalid ends the chain

**Context:** On 2026-12-01 from 02:39 to 04:02 UTC, isan and UniPlay both timed out (5 s each, `cURL error 28`) on every MLBB check: 14 `region_unknown` rows with no provider, and no MLBB order in that window. isan timed out from the prod box and from outside it; UniPlay's checker page loaded but its `ajax/check-region.php` lookup hung for a real ID. Two other stores were tried the same day (read-only, isan's public README sample ID and a made-up one): OuraStore answers 403 to any non-browser request, so it was dropped. Gamevion's `/api/b2c/check` works but reports a non-Malaysian ID as `invalid`. SynoStore's `POST /api/mlbb-region` answered from the prod box while isan was down: a found player gives `{ok: true, nickname, countryCode}` (~3 s for a new ID, ~0.1 s repeated), a made-up one `{ok: false, message: "ID tidak dijumpai…"}`. No captcha, token or cookie.

**Decision (founder, 2026-12-01):**
1. `MlbbPlayerValidator` chain = `IsanMlbbValidator` → `UniplayValidator` → `SynostoreMlbbValidator`, for checkout, the reseller bot and the public Game ID Checker. Synostore's only invalid answer is HTTP 200, `ok: false`, not `unavailable`, with "tidak dijumpai" in the message; anything else is unavailable.
2. A second provider's invalid answer confirms the first and ends the chain, so a customer's typo never reaches Synostore. Synostore is asked only when isan or UniPlay could not settle the answer.
3. Timeouts: isan 3 s and UniPlay 3 s (were 5 s), Synostore 6 s; the chain's 8 s start deadline is unchanged. When isan and UniPlay both time out, Synostore starts at about 6 s and the worst wait is about 14 s (the storefront aborts at 20 s). If UniPlay must re-fetch its cached token while hanging, it can pass 8 s and Synostore is skipped.

**Rationale:** isan and UniPlay are both unofficial and failed together; a third, independent source keeps MLBB checkout open. Synostore is a competing Malaysian store and sees every ID it is sent, so it is last and gated as narrowly as the chain allows.

**Consequence to track:**
- `player_validations.provider = 'synostore'` rows show when it carried a check; `Player validator provider unavailable` warnings naming `SynostoreMlbbValidator` show it failing.
- It is an internal store endpoint, not an API: it can change shape or block us without notice. A changed "not found" message reads as unavailable (blocked checkout, never a wrong invalid).
- A real isan answer slower than 3 s now falls through to UniPlay; isan measured ~0.13 s.
