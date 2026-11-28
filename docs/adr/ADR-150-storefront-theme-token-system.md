# ADR-150: Storefront theme token system — one flat list of complete themes on the Material 3 roles, checked for contrast

> **Standing (2026-11-28):** In force. Replaces [ADR-090](./ADR-090-theme-preset-background-ink-tokens-a-per.md)'s per-affiliate Site Mode (preset + light/dark) with one chosen theme, and retires [ADR-113](./ADR-113-affiliate-theme-preset-dark-mode-for-all-4.md)'s per-preset dark palettes. [ADR-081](./ADR-081-affiliate-storefront-theme-presets.md)'s curated, code-defined set stands.

**Status:** Accepted, 2026-11-28. Asked for by the founder in Malay on 2026-11-28: keep every light preset's colours, rebuild dark mode freely (a dark theme need not be a dark copy of a light one), and make the theme setup maintainable, reliable, scalable and free of patches, to industry standard. The founder also asked whether daisyUI or tweakcn should be adopted. Grilled with the founder the same day (three rounds, Q1–Q16), then stress-tested against the real code and production data (R1–R3; the founder left R1–R3 to Claude). Not money-critical: no price, ledger, voucher or wallet path is touched.

## Context

**How colour works today (traced 2026-11-28).**
- `storefront/src/app/globals.css` declares 42 colour roles in Tailwind v4's `@theme`, named after Material Design 3 (`surface`, `surface-container-lowest`…`-highest`, `on-surface-variant`, `primary-fixed`, `secondary-fixed-dim`…) plus our own additions (`primary-on-surface`, `warning-text`, `success-text`, `nav`, `on-nav`, `on-nav-muted`, `scrim`, `ink`). Its values are Digital Architect light.
- `storefront/src/lib/theme-presets.ts` holds five presets (Digital Architect `default`, Cyber Bumblebee, Red Giants, Cyber Emerald, Hyper Cobalt), each a `tokens` map and four with a `tokensDark` map. `layout.tsx` writes the chosen map into `:root` (nothing for Digital Architect light). The reseller portal's theme picker imports a generated copy (`sync-shared-files.mjs`, CI `theme-preset-drift`).
- Components use the roles only: 75 files, 3 `dark:` classes in the whole storefront. The component layer already follows the root-token-swap pattern daisyUI and shadcn/ui use. What is wrong sits in the token layer:
  1. **Presets are sparse overrides.** Light presets set 17–28 of the 42 roles, dark presets 30–38. Every role left out falls back to Digital Architect **light**. Red Giants, Emerald and Cobalt dark set no `nav`, `success` or `danger`, so light values show in dark mode. Nothing checks completeness.
  2. **Roles added one complaint at a time.** `primary-on-surface` (Bumblebee's yellow is 1.6:1 as text), `on-secondary-fixed-dim`, `nav`/`on-nav`/`scrim` (the Light-Ink Rule, ADR-113 2026-11-10 addendum) each fixed one finding. Two roles are never used: `tertiary-container`, `success-text`.
  3. **Shadows are not tokens.** `neo`, `neo-sm`, `neo-lg` are a fixed navy `rgb(25 25 47 / 0.9)`; a dark theme shows a navy block behind cards and modals. The placeholder stripes (`PlaceholderTile`, `ProductHeaderCard`) are fixed navy too, and `PaymentMethodsSection` uses raw `emerald`/`amber` badges.
  4. **Dark is tied to its light preset** (`tokensDark` inside the preset), so a dark look can't stand on its own.
  5. **Copies kept by hand:** the backend's preset list (`UpdateBrandingRequest`: `in:bumblebee,redgiants,emerald,cobalt`) and the portal preview's own fallback hexes (`ThemeTab.tsx`: `?? "#f7f4ec"`, `?? "#19192f"`…).
  6. **Known contrast failures nobody is warned about:** Emerald dark `on-primary` on `primary` 1.91:1; Red Giants/Emerald/Cobalt dark nav labels 4.33–4.55:1 (build-log 2026-11-27).
- Tailwind v4 silently drops a colour class whose `--color-*` token doesn't exist. The admin and the portal have `color-tokens.test.ts`; the storefront has none.

**Production (read-only, 2026-11-28).** PekanGame `default` light; OhahaStore `bumblebee` light; PajoStore and FixFast Demo `bumblebee` dark. Red Giants, Emerald and Cobalt are used by no brand, light or dark.

**Readers and writers of the theme fields.** Backend: `AffiliateBranding`, the public `BrandingController` (Redis-cached payload, `theme_preset` + `theme_mode`), the portal `Affiliate\Storefront\BrandingController` and its `UpdateBrandingRequest`, `PartnerReadinessService` ("theme chosen" = not `default`). Storefront: `lib/branding.ts` (`wire.theme_preset ?? "default"`), `layout.tsx`. Portal: `ThemeTab.tsx`, `lib/portal.ts`. The admin never reads them.

**What was looked at (2026-11-28).**
- **daisyUI v5:** a Tailwind v4 CSS plugin, about 20 roles (`primary`/`-content`, `base-100/200/300`, `neutral`, `info`, `success`, `warning`, `error`…), 35 built-in themes switched by `data-theme`, components optional (`include`/`exclude`). We would use none of its components and it has no hard-shadow or stroke role; adopting it means a dependency plus a rename for a naming convention.
- **tweakcn** (Apache-2.0): a web theme editor, not a library. It outputs shadcn/ui tokens (`background`, `foreground`, `card`, `primary`, `muted`, `accent`, `destructive`, `border`, `input`, `ring`, charts, sidebar, fonts, radius, shadow offset/blur/colour) as `:root` and `.dark` blocks with an `@theme inline` map; about 42 presets, one of them "Neo Brutalism" (`4px 4px 0` black).
- **neubrutalism.com** is an article about the style (nothing to install). **neobrutalism.dev** (MIT) is a shadcn component library; it would replace our components, and it dropped dark mode entirely in September 2026. Our look comes from the founder's Stitch "Digital Architect" set, a deliberately softened neo-brutalism (ADR-063); the founder keeps it.

**Stress test of the first draft (shadcn names).** Under the "no visual change" rule (decision 3), two old roles may merge only when their values are equal in all five light themes. Computed on the real values: almost none are (`surface-container`/`-low`, `-high`/`-highest`, `outline`/`on-surface-variant`, `primary`/`primary-container` all differ in every theme). A shadcn rename would leave about 15 shadcn names beside about 25 custom ones, rewrite 75 files, and still need hand-filled themes; the Material 3 names are themselves a published standard.

## Decision

1. **Scope: the storefront**, and the portal's theme picker, which reads the same file. The admin and the portal's own UI keep their PrimeReact tokens (ADR-104, ADR-128).
2. **Keep the Material 3 role names.** Remove the two unused roles (`tertiary-container`, `success-text`). Our additions (`primary-on-surface`, `warning-text`, `nav`, `on-nav`, `on-nav-muted`, `scrim`, `ink`, and the new `shadow`) stay, each documented in `storefront/DESIGN.md` with what it colours.
3. **No visual change for an existing light theme.** All five light themes (Digital Architect, Cyber Bumblebee, Red Giants, Cyber Emerald, Hyper Cobalt) render exactly as today. Proven with before/after screenshots of every theme.
4. **One flat list of themes.** Each theme is light or dark and stands alone. A brand picks one theme; every visitor sees it (no visitor toggle, no `prefers-color-scheme` switch). A dark theme is not tied to a light one.
5. **Every theme is complete.** The roles are one list in code; a theme is `Record<ThemeRole, string>`, so a missing role fails the build. No fallback to Digital Architect. Colour values live in one place, the theme file: `globals.css` keeps the role **names** in `@theme` (Tailwind needs them to generate classes) and every theme, Digital Architect included, is written into `:root`. A test checks that the names in `globals.css` equal the role list. Derived values (`on-nav-muted`, the stripe tint) are formulas over theme roles, in one place.
6. **Stroke and shadow colour are theme roles; the structure is fixed.** `ink` (the 2px stroke) and `shadow` (the hard offset shadow) vary by theme. Stroke width, shadow offset and corner radius stay the same in every theme. `neo`, `neo-sm`, `neo-lg`, the placeholder stripes and the payment badges read roles; no raw colour is left in a component except the white plates behind payment logos.
7. **Contrast is checked in CI for every theme.** Text pairs at least 4.5:1: `on-surface`/`surface`, `on-surface`/`surface-container-lowest`, `on-surface-variant` on both, `primary-on-surface` on both, `on-primary`/`primary`, `on-secondary`/`secondary`, `on-nav`/`nav`, `on-nav-muted` composited on `nav`, `on-danger`/`danger`, `on-success`/`success`, `on-warning`/`warning`, `warning-text`/`surface`. Stroke pairs at least 3:1: `ink` on `surface` and on `surface-container-lowest`. Theme values are literal colours (hex), so the test reads them directly; alpha is composited before measuring.
8. **A storefront `color-tokens.test.ts`**, modelled on the portal's, fails when a component uses a colour class whose role doesn't exist. Built first in PR 1.
9. **One `theme` column.** `affiliate_branding.theme` replaces `theme_preset` + `theme_mode`, so an impossible pair can't be stored. Migration: `default`+light → `default`; each light preset → its own id; `bumblebee`+dark → `bumblebee-dark`; any other preset + dark (none on production) → that preset's light theme; null stays null (the platform default).
10. **Expand, then contract.** Release A adds and backfills `theme`, writes both shapes, and the public branding payload carries both; the storefront reads `theme`, falling back to the old pair; `UpdateBrandingRequest` accepts `theme` or the old pair; the portal sends `theme`. Release B drops `theme_preset`, `theme_mode` and the fallbacks. This keeps every affiliate on its own theme while the backend (Forge) and the frontends (Vercel) deploy at different moments and the Redis and Next.js caches still hold the old shape.
11. **The theme ids are generated for the backend.** `sync-shared-files.mjs` writes the list (ids, light/dark, owned-only) to a JSON file the backend validates against; the existing `theme-preset-drift` CI job fails on a stale copy. `UpdateBrandingRequest` no longer lists ids by hand.
12. **Digital Architect stays owned-brands only** (ADR-113). An owned brand may pick any theme; an Affiliate any theme except Digital Architect.
13. **Dark themes.** Red Giants, Emerald and Cobalt dark are removed (unused; their light themes stay). Cyber Bumblebee dark is replaced (founder): it stays as `bumblebee-dark` through PR 1 so no store changes, then PR 2 offers **three new dark themes**, one of them **Black Gold**, built from PajoStore's logo (charcoal ground, metallic gold for buttons and a lighter gold for prices, warm white text, silver-grey strokes; exact values sampled from the logo at build), the other two adapted from tweakcn presets to our structure. The founder picks from screenshots of real pages (home, order page, Night Market), then sees PajoStore and FixFast Demo before and after. A migration moves `bumblebee-dark` to the chosen theme and removes it from the list, released through `staging` → `main` (no hand-run data patch). The founder tells PajoStore on WhatsApp.
14. **tweakcn is the design tool**, through one mapping table from its names to ours (below); no dependency is added. daisyUI and neobrutalism.dev are not adopted.
15. **More light themes later**, when an Affiliate asks; a new theme is one complete map plus a screenshot, gated by decisions 5 and 7.
16. **Delivery: two PRs.** PR 1 is the structure (decisions 2, 3, 5–12) with no visual change; PR 2 is the dark themes (decision 13). Release B of decision 10 follows PR 1's release.

**tweakcn → our roles** (the roles tweakcn doesn't cover are written by hand per theme):

| tweakcn | ours |
| --- | --- |
| `background` / `foreground` | `surface` / `on-surface` |
| `card` / `card-foreground` | `surface-container-lowest` / `on-surface` |
| `primary` / `primary-foreground` | `primary` / `on-primary` |
| `secondary` / `secondary-foreground` | `secondary` / `on-secondary` |
| `muted` / `muted-foreground` | `surface-container` / `on-surface-variant` |
| `accent` / `accent-foreground` | `primary-fixed` / `on-primary-fixed` |
| `destructive` / `destructive-foreground` | `danger` / `on-danger` |
| `border` | `ink` |
| `input` | `outline-variant` |
| `ring` | `secondary-container` (the focus outline) |
| `shadow-color` | `shadow` |

## Rationale

- **The patches came from incomplete, unchecked themes, not from the names.** Complete themes (5), a contrast test (7), a class test (8) and generated id lists (11) remove every patch found in the trace. Renaming would add risk without reducing the role count (stress test above).
- **Material 3 is a published standard** with the surface tiers this storefront actually uses; a mixed shadcn-plus-custom set would be two vocabularies.
- **One flat list** is what the founder described (a dark theme of its own) and the smallest model: one value per brand, nothing to combine, nothing to toggle. A visitor toggle would double the screens to check for every brand.
- **One source of colour values** (the theme file) means Digital Architect is a theme like any other, and the portal preview reads the same complete map with no fallback hexes.
- **Expand–contract** is the standard way to change a field read by separately deployed apps behind caches; skipping it would show every affiliate store in PekanGame's colours for minutes on each deploy.
- **Fixed structure, themed colour** keeps one identity across brands (decision 6) while letting dark themes have strokes and shadows that show.

## Consequence to track

- PR 1 must show identical screenshots for the five light themes and `bumblebee-dark` before and after (home, order page, Night Market, footer, bottom nav and the Menu drawer).
- The contrast test will fail on the current Red Giants, Emerald and Cobalt dark palettes: they are removed in PR 1, not fixed.
- `PartnerReadinessService`'s "theme chosen" reads `theme` after PR 1.
- `storefront/DESIGN.md` (Dark Mode Rules, the Light-Ink Rule) is rewritten for complete themes.
- Release B (dropping the old columns and fallbacks) is a separate PR after PR 1 is live; until then both shapes exist on purpose.
- PR 2: the three dark candidates must pass decision 7 before the founder sees them.

### 2026-11-28 addendum — PR 1 build (structure, no visual change on the live themes)

Built as decided, with these settlements found while building (the founder approved the contrast changes):

1. **Six contrast fixes on unused themes.** Decision 3 and decision 7 met on Red Giants, Emerald and Cobalt light, which failed text pairs. Only text colours change, never a fill: Red Giants `primary-on-surface` `#E51B24` → `#E01A22` (4.35 → 4.52:1); Emerald `primary-on-surface` `#00875A` → `#008357` (4.31 → 4.54:1), `on-secondary` and `on-tertiary` white → `#19192F` (3.17 and 2.66 → 5.42 and 6.47:1); Cobalt `on-secondary` and `on-tertiary` white → `#19192F` (2.61 and 2.37 → 6.58 and 7.25:1). No brand uses these themes. Digital Architect, Cyber Bumblebee and `bumblebee-dark` are unchanged.
2. **The contrast pairs follow real use, features included** (founder: owned-brand features like Membership, Night Market and Joki use colours of their own). Decision 7's list grows to 23 text pairs: adds `on-primary-container`, `on-primary-fixed` (Membership chips), `on-secondary-container`, `on-secondary-fixed-dim`, `on-tertiary` ("New" and package badges, the Joki button), `warning` on `nav` (the Night Market hero), `success` on page and card. `tertiary` as rating stars and the hero's fire icon is decorative and left out. The list lives in `storefront/src/lib/theme-contrast.test.ts`; a feature that puts a new colour on another adds a line.
3. **`on-nav-muted` is a role, not a formula.** Cyber Bumblebee dark sets its own (`#A6A39B`), so a formula would change it. Light themes keep their look with the literal `surface` + `99` alpha (exactly the old `color-mix(… 60%, transparent)`). Only the stripe tint and the shadow alpha stay formulas, over `shadow`.
4. **`shadow` is `#19192F` in every current theme**, applied at 90% by `neo`/`neo-sm`/`neo-lg` and 5% by the placeholder stripes, so nothing moves until a dark theme sets its own.
5. **The source stays TypeScript.** `scripts/sync-shared-files.mjs` imports `theme-presets.ts` (Node 22.18 or later) and writes `storefront/src/app/theme-roles.generated.css` and `backend/config/storefront-themes.json`; `theme-preset-drift` checks both.
6. **Payment badges keep their raw `emerald`/`amber` colours in PR 1** (moving them to roles changes how they look); only their `dark:` variants are removed, which followed the visitor's phone setting instead of the brand's theme. PR 2 moves them to roles, and the colour-class test then bans palette colours.
7. **PR 2 waits for release B.** Until the old columns go, `toLegacy` sends a dark theme without a light base (Black Gold) to an older storefront as an unknown preset.

Verified: every element's computed colours on 9 pages (home, order, Membership, Night Market with dealt cards, Joki, Track Order, Check ID, the Menu drawer at 390 px, home at 1280 px) for the six themes, before and after, through the canvas so colour syntax doesn't matter: Digital Architect, Cyber Bumblebee and `bumblebee-dark` 0 changes; the only changes anywhere are the six fixes above.

### 2026-11-28 addendum — PR 2: the dark themes, released together with PR 1

Revises decision 16 (two releases) and the PR 1 addendum's item 7 (PR 2 after release B).

1. **The dark themes (founder).** From seven candidates shown on real pages with PajoStore's logo (Membership, Night Market, Joki included): **Black Gold** (from PajoStore's logo), **Midnight Cobalt** (deep navy, electric blue, orange) and **Crimson Night** (red-black, crimson, gold). Cosmic Night, Darkmatter, Neon Arcade and Vintage Paper were not taken; more are added when an Affiliate asks (decision 15). Every dark theme's shadow is black.
2. **`bumblebee-dark` is removed.** A migration moves every brand on it to Black Gold (production, read-only 2026-11-28: PajoStore and FixFast Demo). The founder saw PajoStore before and after and tells PajoStore on WhatsApp.
3. **One release for PR 1 and PR 2 (founder).** So that a storefront that predates `theme` never shows a dark brand in PekanGame's colours during the deploy, every dark theme reads as the old `bumblebee` + `dark` pair (`toLegacy`), and an old dark pair maps to Black Gold (`fromLegacy`, `themeFromLegacy`, `LEGACY_DARK`). PajoStore keeps the Bumblebee dark look until its storefront updates, then shows Black Gold. Release B still drops the old pair and these mappings.
4. **Payment badges read roles.** "Active" is `success` on `success`/10 and "Activating" is `warning-text` on `warning`/10, so they follow the theme (on Digital Architect and Cyber Bumblebee: a slightly darker green and a brown-gold instead of Tailwind's emerald and amber). `color-tokens.test.ts` now refuses Tailwind palette colours; `theme-contrast.test.ts` adds `warning-text` on a card.

Verified: the five light themes' values are identical to PR 1 and the only component change is the two badges; Black Gold rendered by the server from the database matches the candidate the founder chose element by element, apart from the badges.
