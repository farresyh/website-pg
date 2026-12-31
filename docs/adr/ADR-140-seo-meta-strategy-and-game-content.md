# ADR-140: SEO meta strategy and per-game content — one meta rule per page type, a structured primary-only "About this game", and the one status that tracks it

> **Standing (2027-01-01):** In force; the **2027-01-01 addendum** revises decision 3: a page never borrows the home page's title or description. The **2026-12-18 addendum** keeps the home `<h1>` but visually hidden. The **2026-12-17 addendum (2)** sets PR B: SEO/GEO pushed for the primary brand in every region, a real 404 from the proxy, region-aware `llms.txt` and internal links; revises ADR-120 decisions 5 and 6, ADR-043 decision 22 and ADR-029 decision 1. The **2026-11-22 addendum** keeps another brand from naming the primary: legal pages are noindex off the primary brand. The **2026-12-17 addendum** keeps game content per locale (`ms` for Malaysia, `en` for Singapore and the Philippines). Build and live status: [`prd.md` §15](../prd.md). The text below is a dated record; a later addendum in this file overrides earlier text, including the **Status** line.

**Status:** Accepted (design only). Grilled with the founder in three rounds (`/mattpocock-skills:grilling`, Q1–Q17) after a live audit of Search Console, the code and the public catalog API, then stress-tested against real code (the findings are decisions 5, 7, 8 and 11). Build: two PRs into `staging` (PR 1 meta strategy, PR 2 game content), one branch each, after the founder has read this file. PRD §16 item 178.

**Context:** The founder asked why almost no game page is indexed. Verified 2026-11-11 (Search Console for `pekangame.com`, `curl` as Googlebot, the public catalog API, Google Trends for Malaysia):

- **Google has never crawled a game page.** 10 pages are indexed (home, `/check-id` and its five children, `/price-list`, `/about-us`, `/refund-policy`); none is under `/order/`. 41 are "Discovered – currently not indexed" with *Last crawled: N/A*: the 37 `/order/*` pages, `terms`, `privacy`, `track-order` and `/joki`. The two "Crawled – currently not indexed" URLs are a font and an icon.
- **Everything mechanical is clean.** `robots.txt` allows all; Crawl Stats (the property's data runs from 6 Oct): 632 requests, 96% 200, no 5xx, host status "No problems", TTFB about 0.2 s on `curl` (five requests); the sitemap (48 URLs, 37 games) was read on 10 Nov, Success; every page has a self canonical and no `noindex`; the home page's raw HTML has 37 unique plain `<a href>` links to the game pages with descriptive anchor text and no `nofollow`, and Google's stored copy of the home page (URL Inspection, View crawled page) contains the same links.
- **What Google does with the site.** Crawl Stats: HTML is 9% of requests, purpose is Refresh 98% and Discovery 2%: Googlebot re-reads what it knows and rarely explores. The Links report shows **0 external links**. Performance (3-month view, data from 6 Oct): 140 clicks and 353 impressions from 9 queries, almost all brand ("pekangame" 45 clicks, "pekan game" 28, "pekgam" 58 impressions and 1 click). Google's own crawl-budget guide says demand depends on size, update frequency, page quality and relevance, that more popular URLs are crawled more often, and that duplicate content wastes crawl time.
- **The game pages have almost no content of their own.** Of 37 games, 26 have an empty `description` and 10 have a short region notice (9 Mobile Legends at ~20 words, PUBG 39). All 37 `seo_title` and `seo_description` are empty by ADR-120 decision 5, so one template writes every title and description. The page body is the price grid plus ADR-120's generated fact line; `description` and `important_notes` show only in the ADR-109 popup.
- **Meta has no rule.** `default_meta_title` / `default_meta_description` are null in the admin, so the home page, `about-us`, `refund-policy` and `track-order` all fall to one hardcoded English sentence ("Fast, secure game top-ups at PekanGame. Delivered in 3 minutes.") as their description. Static page titles are hardcoded in each `page.tsx`. Every indexed page's meta is English; the game template is mixed ("Top Up {game_name} Murah & Instant Delivery | {store_name}").
- **What Malaysians type is mixed too** (Google Trends, Malaysia, 12 months, relative): "top up mlbb" 15, "topup mlbb" 9, "top up mobile legends" 8, "beli diamond ml" 4, "diamond mlbb murah" 2; rising: "diamond ml murah", "top up ml murah"; "codashop" recurs. Volumes are small, so this is direction, not a measurement. The game template is close to how people search; the static pages are what is off.
- **Dead and misleading fields.** `seo_title_local`, `seo_description_local` and `seo_keywords` are read by nothing in `storefront/` (ADR-109 already noted it); `_local` holds one literal template with unreplaced `{game_name}` tokens on 37 of 37 games, `seo_keywords` is empty; they are referenced in five places (admin page and type, `Game`, `UpdateGameSeoRequest`, `CatalogController`) plus the original migration. `GameSeoController::index` sets `seo_status` from "`seo_title` AND `seo_description` filled", and `Admin/SeoController` builds the "SEO Complete" card the same way, so after decision 5 of ADR-120 every game reads "missing".
- **Sitemap hygiene.** Static routes use `lastModified: new Date()` (always "now"); a game's `lastmod` is its `created_at`; `no_index` exists only in the detail payload (`CatalogController::publicGameDetail`), not in the index summary the sitemap reads, so a game the admin marks `noindex` would still be listed.
- **Games arrive three ways** (`GameController`, `SupplierProductController`, `JokiCatalog`) without anyone writing content. All 37 were created in September 2026; none since 29 Sept.
- **Seams already there:** `$brand->is_primary` (one row, DB-enforced; `PlayerCheckController` uses it for ADR-123 decision 10); the per-brand caches (`catalog.index.brand.{id}`, Next's Data Cache partitioned by `X-Storefront-Host` + `__brand`); the save path (`GameSeoController` already calls `forgetIndexCache` and `forgetPackagesCache`); `jsonLdHtml` (escapes `<`); a FAQPage builder inline in `app/page.tsx` (ADR-120 decision 13); the Reseller API catalog (`ResellerApi/CatalogController`) selects explicit `Game` columns, so a new column cannot leak through that endpoint (PR 2 re-checks the other Reseller API reads of `Game`).

**Decision:**

*Part 1 — meta strategy (PR 1)*

1. **One registry for static page meta.** A single file in `storefront/src/lib` gives each static route (`about-us`, `terms`, `privacy`, `refund-policy`, `track-order`, `price-list`, `check-id`) its own title and description, with `{store_name}`, so an affiliate's copy carries its own name. Not an admin table: this text has no business decision in it and almost never changes; the cost is that editing it takes a release. The home page keeps using `default_meta_title` / `default_meta_description` from the admin; the hardcoded English fallbacks are removed (the founder fills the two fields after release).
2. **One vocabulary rule (revises ADR-120 decision 6).** Meta for brand and game pages uses the words Malaysians type: gaming terms stay English ("top up", "diamond", "UC", "instant"), with "murah" and "Malaysia", and the common short forms ("MLBB", "ML") where natural. No page-level meta states a delivery time the data does not give (the "3 minutes" claim goes). The page UI stays English and `lang="en"`.
3. **Game meta description chain (revises ADR-120 decision 5):** per-game `seo_description` (an exception) → the game's `content_summary`, cut at a word boundary to about 155 characters (primary brand, published only, decision 5) → `meta_description_template` → `default_meta_description`. The title chain is unchanged. An affiliate has no summary, so it keeps the template.
4. **Sitemap.** Static routes carry no `lastmod`. A game's `lastmod` is `content_published_at`, else `created_at`; price changes never move it. Games with `no_index` are left out; the index summary gains `no_index` (not a secret, sent to every brand). Organization JSON-LD gains `alternateName` for the primary brand, computed by splitting the CamelCase store name ("PekanGame" → "Pekan Game"; omitted when it does not split): people type "pekan game" and "pekgam", and the entity should resolve. No new field.
5. **Remove the dead fields in two releases (expand/contract).** Release 1 stops every read and write of `seo_title_local`, `seo_description_local` and `seo_keywords` (admin, `Game`, request, controller, type). A later release drops the three columns, so an instance still running the old code during a zero-downtime deploy never writes to a missing column. The founder accepted the loss: the data is one repeated template and an empty column.

*Part 2 — per-game content (PR 2)*

6. **Four columns on `games`, structured, plain text, all optional:** `content_summary` (≤300 characters: one or two sentences, what `llms.txt`, JSON-LD and an AI answer quote), `content_about` (≤2000, paragraphs split by a blank line, no HTML or markdown), `content_faq` (JSON list of `{question ≤150, answer ≤500}`, at most 8), and `content_published_at` (nullable timestamp). Validated in a FormRequest. Status is derived, never stored: **Empty** (no field filled), **Draft** (filled, not published), **Published**. Editing published content takes effect at once. The prefix `content_` keeps it apart from the ADR-109 `description` / `important_notes`, which stay the customer notice in the popup; the Edit Game label "Description (optional)" becomes "Customer notice (popup)".
7. **Primary brand and published only, enforced at one backend seam.** `CatalogController` emits the content keys in the game detail, and `content_summary` in the index summary, only when the resolved brand is `is_primary` **and** `content_published_at` is set. The storefront renders what it receives, so the page, `llms.txt`, JSON-LD and the sitemap `lastmod` cannot leak a draft or reach an affiliate. A non-primary owned brand gets nothing either, which matches "only PekanGame". Same rule as ADR-123 decision 10, same flag.
8. **One status, not two.** The content status replaces the `seo_status` field-completeness reading in `/admin/seo/games` (filter, column, summary) and the "SEO Complete" card on the overview, which become "Published N of M". "Tracked games" is one predicate, defined once on the backend and used by the sitemap and the admin count: active, visible to the primary brand, not `no_index`. Per-game `seo_title`, `seo_description` and OG image stay as exceptions and stop counting as "missing" when empty.
9. **Where it renders.** On `/order/[slug]`, after the reviews section (`GameReviewsSection`) and before the footer, so the buying flow does not move and the reviews stay next to it. Page order: product card, fact line, checkout form, reviews, About + FAQ, footer (founder confirmed 2026-11-11). Server-rendered, visible (no collapse, no popup), under an `<h2>`, with `lang="ms"` on the section, as React text nodes. The FAQ renders visibly and the same items feed `FAQPage` JSON-LD through **one shared builder**, extracted from `app/page.tsx` (the home FAQ uses it too), with a test that the JSON-LD questions equal the rendered ones. Product JSON-LD `description` takes `content_summary`, else the meta description. An empty or draft section is absent: the page stays on sale and indexable.
10. **GEO.** `llms.txt` appends the summary to a game's line (primary, published only). No `llms-full.txt`, no per-page markdown endpoint (ADR-120 already rejected them for lack of adoption evidence). This is the one admin-authored field `llms.txt` has; ADR-043 decision 22's "no admin-authored field" gets an exception for it.
11. **Content is written by a person, grounded in real inputs.** The founder reviews and enters it through the admin; there is no generator in the app and no import command. Claude drafts from catalog data (region, ID format, delivery mode, packages) and official publisher sources, with the sources cited, in one file for review. Siblings in a `family` (MLBB ×10, Free Fire ×6, Valorant ×5) must differ materially (region lock, currency, payment methods, delivery, accepted ID or server), no inheritance logic; a one-off similarity check on the drafts runs before entry and is not kept in the repo. Order: MLBB, Free Fire, PUBG, Genshin, HSR, ZZZ, Valorant, Wuthering Waves first, the rest after. Content language: Malay, casual, English gaming terms kept. An in-app draft generator becomes its own ADR only if new games start arriving often.
12. **Admin.** The fields live on **Admin → SEO → Games → [game]**, which PR 2 rebuilds on the PrimeReact `components/ui` kit (ADR-038; `/admin/orders` is the style benchmark) so it is not half old, half new. Only an admin edits it.

*Measuring*

13. **Baseline 2026-11-11:** 10 indexed, 41 "Discovered", no game page crawled, HTML 9% and Discovery 2% of Crawl Stats, 0 external links, 140 clicks. Re-check at +2, +4 and +8 weeks after PR 2 is live: a game's *Last crawled* is no longer N/A, "Discovered" falls, Discovery % rises, external links above 0. After PR 2 the founder requests indexing for the five top game pages. Backlinks from the brand's social profiles to specific game pages are a founder action with no code; without them the effect is expected to be slow. Results go in `docs/build-log.md`.

**Rationale:** The audit removed every mechanical cause, so what is left is low crawl demand for a new domain with no outside signal and thirty-seven pages that differ only by name. Content cannot make Google crawl a page it has not read, so it is not the whole answer: it is what keeps a crawled page indexed and quotable, and it is the part the codebase controls. Backlinks are the part it does not, which is why decision 13 names them. Every piece reuses a seam that exists (`is_primary`, the per-brand caches and the purge in the save path, `jsonLdHtml`, the FAQ builder, the ADR-038 kit), and each new field has one writer (the admin), one derived status and one enforcement point, so nothing is patched twice. Rejected: a per-affiliate or shared-with-affiliates version (duplicate text across domains, and it would dilute the brand the founder wants to build); `noindex` on affiliate storefronts (their paid product, ADR-120 decision 1); an admin table for static page meta; an in-app generator (new games are rare and a name-only generator invents facts); family inheritance (new logic and edge cases for 29 pages); `llms-full.txt` and markdown endpoints.

**Consequence to track:**
- **Founder admin actions:** after PR 1 is live, fill the primary's `default_meta_title` and `default_meta_description` (record before and after in `docs/build-log.md`); after PR 2, enter the reviewed content in family batches and press Publish.
- **Release order:** PR 1 and PR 2 are independent. PR 2's migration is additive. The three-column drop (decision 5) ships in a release after PR 1 is live. Rolling back content is unpublishing; nothing else depends on it.
- **Tests (the invariant matrix):** brand (primary, affiliate) × status (empty, draft, published) × surface (game detail, index summary, `llms.txt`, JSON-LD, sitemap `lastmod`): only primary × published carries content. No two indexable static pages share a description. FAQ JSON-LD equals the rendered FAQ. A `no_index` game is not in the sitemap. A content save purges the catalog caches (`forgetIndexCache`, `forgetPackagesCache`) and revalidates the storefront.
- **Docs at build:** PRD §15 SEO row, ADR index rows for ADR-029, ADR-043, ADR-120 and this file, and the dated addenda added with this ADR.
- **Affiliate storefronts do not change** beyond the unique static meta and the honest `lastmod`. If an affiliate's own Search Console ever shows its pages outranking `pekangame.com`, ADR-120 decision 1's "index my storefront" toggle is still the planned response.
- **Not verifiable from here:** whether Google will crawl the game pages after this. The checkpoints in decision 13 are how we find out; if the pages are still undiscovered at +8 weeks with content published, the cause is outside the site and the next step is outreach, not more markup.
- **Admin screen and `lang="ms"` are untested until built;** the PR 2 verification needs a live admin screenshot and `getComputedStyle`, not code reading (AGENTS.md step 6).

### 2026-11-11 addendum — PR 1 build notes (decisions 1–5)

PR 1 is built on `feature/seo-meta-strategy`. Where the build had to choose, it chose as follows:

- **Decision 4's "primary brand" needed a source.** `GET /api/catalog/branding` now carries `is_primary` (`(bool) $affiliate->is_primary`, optional on the storefront wire so an older backend parses as false). `alternateName` is `spacedBrandName(storeName)` in `lib/brand-name.ts` ("PekanGame" becomes "Pekan Game"; null when the name has no CamelCase boundary).
- **Decision 1's "remove the hardcoded English fallbacks" is read as "replace them".** An empty `default_meta_title` or `default_meta_description` now falls to the registry's `home` entry, not to nothing, so the home page never ships without a description while the founder has not filled the two fields. The admin value always wins.
- **`price-list` and `check-id` keep their English wording**, moved into the registry unchanged: the first is for resellers, the second already earns impressions for English queries. Their titles and descriptions were unique before.
- **The sitemap rule also governs `llms.txt`.** Decision 4 named only the sitemap; both now read one filter, `indexableGames()`, so a `noindex` game is in neither. The index summary carries `no_index` for every brand (not a secret).
- **A game's `lastmod` is still `created_at` in PR 1**, and a game with no date has none (it used to get "now"). The publish date arrives with `content_published_at` in PR 2. Likewise the `content_summary` step of decision 3's description chain, which needs the column; PR 1 leaves the chain as ADR-120 set it.
- **Decision 5, release 1:** the three fields are out of `Game::$fillable`, `UpdateGameSeoRequest`, `CatalogController`, the admin screen and its type. The columns still exist, so `GET /api/seo/games/{id}` (admin) still returns them inside the model until the drop release. The static-page meta logic and the sitemap rows live in dependency-free modules (`page-meta.ts`, `sitemap-entries.ts`, `indexable-games.ts`) because the storefront's `node --test` cannot resolve the `@/` alias.

### 2026-11-11 addendum — PR 2 build notes (decisions 6–12)

PR 2 is built on `feature/game-content`. Where the build had to choose:

- **One writer, one reader.** `PUT /api/seo/games/{game}/content` (`Admin\GameContentController`, `UpdateGameContentRequest`, super_admin like the other SEO routes) is the only writer; it is separate from the override save (`PUT /api/seo/games/{game}`). `Game::publishedContentFor(Affiliate $brand)` is the only reader, and `CatalogController` the only caller. A surface that must not carry content has no key at all (not a null).
- **`content_published_at` is the last publish or change of published content.** It is set when a game is first published and when its text changes while published; saving unchanged published content keeps it; unpublishing clears it. It is the sitemap `lastmod` (decision 4), sent in the index summary as `content_published_at` for the primary brand and published games only. Publishing a game with every field empty is refused (422).
- **Tracked games** are one definition on each side: `Game::scopeTracked()` (active, not `no_index`) for the admin's counts and sitemap URL count, and `indexableGames()` for the storefront's sitemap and `llms.txt`. They must change together.
- **Admin.** `seo_status` is gone; the list and the overview use the content status. The overview's recommendations are now "N active game(s) have no page content" (warning) and "N game(s) have a draft that is not published" (info); the old title, description and OG-image recommendations (which asked the founder to fill what ADR-120 left blank) are removed. `sitemap_url_count` is 6 plus the tracked games; the optional pages depend on the brand and are not counted. Only the edit screen was rebuilt on the PrimeReact kit; the overview and list keep their older classes.
- **On the page** (`GameAbout`): the summary is the lead paragraph, then the About paragraphs, then the FAQ as visible questions and answers, headed "Tentang {game}" and "Soalan Lazim", `lang="ms"`, after the reviews and before the footer. Product JSON-LD `description` is the full summary (up to 300 characters); the meta description is the summary cut at a word inside 155 characters.
- **The FAQ is one array and one builder** (`lib/faq-json-ld.ts`, also used by the home page), so the `FAQPage` questions equal the rendered ones by construction. There is no component-render test for it (the storefront has no component harness); it was read live.
- **Freshness depends on the existing purge.** A content save calls `GameController::forgetIndexCache()`, which clears the backend's catalog cache and, where `NEXT_REVALIDATE_URL` and `NEXT_REVALIDATE_SECRET` are set, the storefront's Next cache. Where they are not set the storefront shows a change within its 300 s cache. Check on prod at release.

### 2026-11-11 addendum — "tracked games" uses the catalog's own visibility rule

The PR 2 build notes above define `Game::scopeTracked()` as "active, not `no_index`". That was narrower than decision 8 ("visible to the primary brand") and drifted on production: the admin counted 38 tracked games, the sitemap listed 37. The difference was `joki-mlbb`, which the catalog leaves out through `AffiliateGame::hiddenGameIdsFor` (brand-hidden games plus every joki game, ADR-126 decision 2) and the scope did not. So "Published N of M" and `sitemap_url_count` were one too high.

`scopeTracked()` now reads that same seam for the primary brand: active, not in `hiddenGameIdsFor(primary)`, not `no_index`. Adding `is_joki = false` alone was rejected, because a game the founder hides on PekanGame would drift the count the same way. A test pins the invariant: the tracked games equal the primary brand's catalog listing minus `no_index`, with an inactive, a `noindex`, a joki and a primary-hidden game in the fixture. The storefront's `indexableGames()` still only drops `no_index`, because it reads that already-filtered listing.

### 2026-11-22 addendum — another brand never names the primary in search

**Status:** Accepted, 2026-11-22 (founder, in Malay: searches for PekanGame showed OhahaStore as "under PekanGame"; the focus is SEO and GEO).

**Context.** A live read of ohahastore.com and pajostore.com (2026-11-22) found the primary's name in visible text on four page types: the home page's "Why Choose PekanGame?" (hardcoded), and the shared legal text (Terms, Refund Policy, About Us), which carried literal "PekanGame"/"Pekan Game" where it should have carried `{store_name}`. pekangame.com names no other brand. The legal text also names the operating company (LWF Group Sdn. Bhd., registration number) and the shared support email, which the law and CHIP require and the founder keeps.

**Decision.**
1. **The home page heading uses the serving brand's `storeName`.**
2. **A legal page (`/terms`, `/privacy`, `/about-us`, `/refund-policy`) is indexed on the primary brand only.** On another brand it stays reachable (CHIP and customers need it) with `robots: noindex, follow`, and that brand's sitemap leaves it out (`legalPageRobots()`, `LEGAL_PAGE_PATHS`, `buildSitemapEntries({ legalPages })`). `llms.txt` never listed these pages.
3. **The legal text is written with `{store_name}`, never the primary's name.** The founder fixed most of it in the admin; the rest (Terms ×4 including the link to `pekangame.com/refund-policy`, About Us ×4, Refund Policy ×2) was replaced through the admin's own editor on 2026-11-22. The shared email `business@pekangame.com` stays (founder).

**Not changed.** The `PG-` order number prefix (founder: not a search or AI signal). Image URLs on `cdn.pekangame.space` (a weak signal; revisit only if image search shows the link).

**Consequence to track.** After release, request indexing in Search Console for each other brand's home page and four legal URLs; snippets usually follow within days to weeks, AI answers later.

### 2026-11-22 addendum (2) — a brand promises only what it offers, from one answer

**Status:** Accepted, 2026-11-22 (founder, after a whole-wording audit and a grill: "maintainable, reliable, scalable, no patching").

**Context.** PajoStore's home page said "Cheaper With Membership", but an affiliate never has Membership. The cause was not the owned/affiliate toggle. `Affiliate::membershipEnabledEffective()` and `jokiEnabledEffective()` already held the rule, and the menus, `/membership`, the sitemap and checkout obeyed it. The storefront had no single answer to "does this brand offer X": the layout inferred Membership from `listPlans().length`, the footer and sitemap fetched the Game ID Checker families, the sitemap fetched the joki catalog, and the home page's hero and "Why Choose" cards asked nothing. They were written for the primary and promised Membership, "within 3 minutes" and 24/7 support on every brand. The same audit found the same class of problem in shared admin content: the central Meta Templates said "Nikmati harga diskaun ahli, proses automatik saat demi saat" on every brand's game pages; the delivery time was stated five different ways ("3-Minute", "within 3 minutes", the "1–3 minutes" fallback in two places, the FAQ's "1–10"); and the About Us partnership link pointed at an affiliate's Gmail on every brand, the primary included (fixed by the founder in the admin, 2026-11-22). Founder's facts: most orders take 1–5 minutes and some games 5–30; WhatsApp support runs 11am–2am, not 24/7.

**Decision.**
1. **`BrandCapabilities` is the one answer.** `/api/catalog/branding` carries `capabilities: {membership, joki, price_list, check_id}`. Each flag calls the rule the feature's own endpoint uses, never a copy: Membership is `membershipEnabledEffective()` plus a plan to sell, Joki is `jokiEnabledEffective()` plus a calculator set up, the price list is an owned brand with a listed tier, and the Game ID Checker is a family the brand sells. `BrandCapabilitiesTest` holds every flag equal to its endpoint on the primary, an owned brand and an affiliate. The flags are read fresh on each call, outside the branding cache (like `payments_enabled`), so no toggle needs a new purge.
2. **The storefront reads `branding.capabilities` everywhere and infers nothing:** the menus (`SiteConfigProvider`), the footer, the sitemap, `llms.txt`, the home page, and the metadata of `/membership`, `/joki`, `/price-list` and `/check-id`. A feature page on a brand without the feature returns `CLOSED_PAGE_META` ("Page not found", noindex), so neither the tab title nor a snippet names the feature. An older backend without `capabilities` reads as "offers nothing", the safe side.
3. **The home page's promises are a pure function of the brand** (`lib/home-highlights.ts`, tested per kind of brand). The third "Why Choose" card is Membership only where the brand sells it, otherwise "Wide Game Selection" with that brand's own game count. Membership copy says "every game that shows a member price", not "all games", because member pricing is per game.
4. **Two storefront facts move to Settings → Platform:** `delivery_estimate` (default "Average delivery: 1–5 minutes") and `support_hours` (null until set). The hero, the Popular Picks note, the "Why Choose" cards, and every game without its own delivery text (`Game::effectiveDeliverySubtext()`) read them. A slower game keeps its own text. No delivery number is left in storefront code.
5. **Text every brand renders never names the primary** (`App\Rules\SharedBrandText`): FAQ, the central Default Meta and Meta Templates, a game's SEO overrides, description, notes and delivery text, the platform storefront facts, and a CS knowledge entry with no brand. Any form is refused (joined, spaced, or inside an email or link), read from the primary's branding so a rename needs no code change. The legal pages are exempt: they name the operator by law. Game content (`content_*`) is exempt: the backend sends it to the primary only. A promise of a feature only some brands offer cannot be machine-checked, so each of those admin editors shows one shared note (`SharedTextNote`).

**Not changed.** Image URLs on `cdn.pekangame.space` (only visible in page source, the same depth of research as opening About Us; moving them onto each brand's domain would put every image through Vercel). CS entry #3's "halaman member" (only a member ever receives the code it is about). The order tracker's "beyond 10 minutes" support hint (a support rule, not a delivery promise).

**Consequence to track.** After release: set the support hours in Settings → Platform, replace the Meta Templates and FAQ #1 wording in the admin, and run the four-domain live check (no other brand's name in any brand's HTML). A new owned brand or affiliate needs no setting beyond the toggles it already has.

### 2026-12-17 addendum — game content per locale (ADR-154 PR A)

**Status: Accepted** (founder, 2026-12-17). Before Singapore or the Philippines opens, a game page there must not show Malaysia's Malay About and FAQ, whose FAQPage JSON-LD names DuitNow, FPX and Touch 'n Go (the 2026-12-17 GEO audit, ADR-154). Three read-only forks stress-tested the plan against the backend, the storefront and the admin before the build; their findings are folded in below.

1. **A game's content is kept per locale, in one table** (revises decision 6's storage). `game_contents` has one row per game and locale: `summary`, `about`, `faq`, `published_at`, with the same limits as decision 6 and unique on game and locale. Malaysia's Malay content moves there as `ms`, copied exactly (`published_at` kept, so no sitemap `lastmod` moves). The four `games.content_*` columns are dropped in a later release, after this one is live, because the old code still reads them during a zero-downtime deploy. No reader falls back to them.
2. **Locale, not region.** Singapore and the Philippines share one English set (ADR-154 decision 3), so keying content by region would keep the same text twice and let it drift. `Region::locale()` is the one mapping: Malaysia `ms`, Singapore and the Philippines `en`. A new language (Indonesian) is a new value, with no schema change.
3. **The seam stays one** (revises decision 7): `Game::publishedContentFor($brand, $region)` returns the content of the region's locale, for the primary brand only, once that locale is published. A blank or draft English set gives nothing abroad: no About, no FAQ or FAQPage JSON-LD, and the meta description falls to the region's SEO text (ADR-154 PR 7b-3 addendum, decision 3). It never falls back to Malay. The catalog loads every game's content with one query.
4. **The payload names its locale**, and the storefront section takes its `lang` and its two headings from it ("Tentang {game}" and "Soalan Lazim" for `ms`, "About {game}" and "FAQ" for `en`). The storefront never derives a language from the region, so the mapping has one home.
5. **Admin → SEO → Games → [game]** edits each locale in its own tab, each with its own Publish, and its own honest `published_at` (decision 4): saving one locale never moves the other's date. The list and the overview show a status per locale. The English tab carries a note, not a validation rule: the text is shown in two countries, so it names no payment method and no delivery time. A rule would need a second list of payment-method names, which change with the gateways. Add one only if a slip happens.
6. **Who writes the English:** as decision 11. Claude drafts it from the published Malay text, the founder reviews it and publishes it in the admin. No translate button: this is a one-off for 18 games.

**Rationale.** Content has one home and one seam, and the region-to-locale mapping one definition. Keeping Malay in the `games` columns beside an English table would give every reader, the status and the admin two branches for one concept.

**Consequence to track.**
- The contract migration drops `games.content_*` (and the model's fillable entries and casts) in the release after this one.
- PR B reads the same `Region::locale()` for Malaysia's `<html lang>` and `hreflang`.
- ADR-154 PR 7b-3 addendum point 6 ("the summary stays as the description abroad") is superseded: abroad the summary is the English one.

### 2026-12-17 addendum (2) — PR B: SEO/GEO for the primary brand across regions

**Context.** Two read-only audits on 2026-12-17 (GEO and technical SEO) were followed by a three-layer stress test (storefront, backend, analytics) and a Search Console read.

Search Console:
- It knows 56 pages: 16 indexed, 33 "Discovered – currently not indexed", and 3 "Crawled – currently not indexed".
- Googlebot fetched 142 HTML pages in 70 days, about 2 a day, and 37% of those were the home page. Every response was 200, with an average of 461 ms.
- Almost every game page Google did fetch was indexed. Free Fire Singapore was fetched five times and not indexed. It has no content of its own and is near-identical to Free Fire Malaysia.
- There are 5 external links in total, and 3 of them come from our own brands.

The block is crawl demand, which follows authority and links. It is not page quality. So the fix is links and content, not `noindex`; the founder rejected hiding the pages.

**Decisions (founder, 2026-12-17).**

1. **The SEO/GEO push is the primary brand's (PekanGame), in every region it sells in: MY now, SG and PH next, ID later.**
   - Other owned brands and affiliates keep today's SEO: their own canonical origin (ADR-120), their own sitemap, and they stay indexable.
   - Malaysia stays `lang="en"` / `en-MY`, because the storefront's interface is English. The Malay blocks carry `lang="ms"`. Translating the interface would be a separate project.
2. **One gate for "primary only".**
   - The public branding payload carries `company` (legal name, registration number, address, from `PlatformSettings::sellerBlock()`) for the primary brand and `null` for any other.
   - The storefront's Organization JSON-LD and `llms.txt` company block render only when it is set. No new `isPrimary` checks.
   - A change to the company fields purges the storefront, like the other public settings.
3. **A real 404 is decided in `proxy.ts`, never in the page.** In Next 16 a page's `notFound()` runs after the root `loading.tsx` has started streaming, so it can only send 200 with `noindex`.
   - The storefront-status verdict, already cached per host and region in the proxy, also carries what the brand serves in that region: its game slugs, its check-id slugs and its capabilities.
   - The proxy answers 404 for a game, check-id or capability page outside that list, after SEO redirects.
   - If the status API fails, the proxy falls back to serving the page (today's soft 404). The page's own `notFound()` stays as a second layer.
4. **`llms.txt` follows the sitemap's region loop.** It has one section per region the brand sells in, with that region's currency, its prefixed URLs and its English or Malay summaries.
   - On the primary brand it also carries a facts block: company, contact, "no account needed", automatic delivery with the time shown per game, and store-credit refunds with a link.
   - Legal pages are listed on the primary only, matching the 2026-11-22 addendum.
5. **Structured data and meta, per region.**
   - Organization gains `legalName`, `identifier`, `address` and `contactPoint` on the primary.
   - Offers gain `eligibleRegion` and `seller`.
   - The game breadcrumb is Home (the region's root) → game. The category step is dropped, because there is no category page.
   - `og:locale`, `og:site_name` and `og:type` come from the one canonical-metadata helper.
   - The sitemap lists `/membership` wherever `capabilities.membership` is true, and every entry carries its hreflang alternates.
6. **The home page has one visible `<h1>`:** the region's home SEO title without the brand. The hard-coded home SEO blurb moves to the region's SEO text in the admin, so no unprovable claim like "fastest" stays in code.
7. **Internal links.** Every game page ends, after About and FAQ and before the footer, with:
   - "Other regions": the same game family in the brand's other catalogs;
   - "More games": the same category.
   Both are server-rendered and in the region's catalog. The price list links every game.
8. **IndexNow.** The backend pings IndexNow (Bing and others) when a game's content is published, a brand's regions change, or the catalog changes. The key file is served from the storefront root, for the primary brand only.
9. **GA4 events carry a `region` parameter.** The founder registers it as a custom dimension in GA4.
10. **A new region is one entry.**
    - `Region::foreign()` is computed from `cases()`, and `Region::locale()` is an explicit `match`.
    - The storefront's region-prefix pattern is built from `REGIONS`.
    - Adding ID for SEO is then the enum entry and its configuration. Payment and FX for ID are separate work.

**Not in PR B.**
- `noindex` on thin variants, rejected: the cause is crawl demand.
- "Request indexing", which the founder deferred.
- SG/PH cookie consent and privacy wording, a legal decision before opening.
- Bing Webmaster and the `/sg/` and `/ph/` Search Console properties, which are dashboard tasks for the founder.
- The 18 Malay content drafts: Claude drafts them after PR B and the founder reviews them.

### 2026-12-18 addendum — the home `<h1>` is visually hidden

**Status:** Accepted, founder's decision, 2026-12-18.

**Context.** Decision 6 of the 2026-12-17 addendum (2) put a visible `<h1>` above the home hero: the region's home SEO title without the brand. Live, it sat between the header and the hero banner, a line the home design has no place for. The founder wants it gone from view without losing what it gives search.

**Decision.** The `<h1>` stays in the page, with the same text from the same source, and is visually hidden (`sr-only`). Search engines, AI crawlers and screen readers still read it as the page's one top heading. Decision 6 is otherwise unchanged.

**Rationale.** A visually hidden heading is a standard accessibility pattern and is read like any other text in the DOM. Its text is the page's own SEO title, not text stuffed for crawlers, so it does not risk being read as hidden spam. A visible heading is a slightly stronger signal; the founder chose the design over that margin.

**Consequence to track.** If the home design later gains a natural place for a heading, show it there again rather than adding a second `<h1>`.

### 2027-01-01 addendum — a page never borrows the home page's title or description

**Status:** Accepted, founder's decision, 2027-01-01. Revises decision 3's chain, ADR-120 decision 5's fallback order and, in ADR-154's PR 7b-3 addendum, the English built-in game title and the tokens.

**Context.** `default_meta_title` and `default_meta_description` were written as a fallback for any page, then became the home page's own text (decision 1). The game chain still ended in them. Once Singapore and the Philippines had their home text but blank templates, all their game pages carried the home page's one title. `/membership`, which had no description, showed the home page's too. Filling the templates in the admin (done 2027-01-01) hides this; blanking one would bring it back.

**Decision.**

1. **The default pair is the home page's only.** A game page's title: per-game override (Malaysia) → template → built-in. Its description: override (Malaysia) → summary → template → built-in. The admin calls the two fields "Home page meta title" and "Home page meta description"; the column names stay.
2. **The English built-in is "{game_name} Top Up, Pay in {currency} | {store_name}"**, the words the founder's templates use. The old one read "Top Up Valorant Singapore in Singapore". `{currency}` (MYR, SGD, PHP) is a token in every SEO text field.
3. **Membership is in the page registry**, in Malay for Malaysia and English abroad.
4. **Every page sets its own description or is not indexed.** `page-meta.test.ts` reads every `page.tsx` for it. It found the order status page, one customer's order: `robots.txt` blocks `/order/status` but not `/sg/order/status` or `/ph/order/status`. The page is `noindex` now, in every region.

**Consequence to track.** Legal, Track Order and Membership pages read the same in Singapore and the Philippines, and the Game ID Checker the same in all three. That is one page per region with hreflang, not a duplicate to fix.
