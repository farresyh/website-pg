---
name: PekanGame Storefront
description: Guest-checkout neo-brutalist game top-up storefront, whitelabeled across affiliate brands via swappable themes (ADR-150)
colors:
  primary: "#6b38d4"
  on-primary: "#ffffff"
  primary-container: "#8455ef"
  on-primary-container: "#fffbff"
  primary-fixed: "#e9ddff"
  on-primary-fixed: "#23005c"
  primary-on-surface: "#6b38d4"
  secondary: "#00687a"
  on-secondary: "#ffffff"
  secondary-container: "#57dffe"
  on-secondary-container: "#00363f"
  secondary-fixed-dim: "#4cd7f6"
  on-secondary-fixed-dim: "#19192f"
  tertiary: "#b10e6b"
  on-tertiary: "#ffffff"
  warning: "#ffd700"
  ink: "#19192f"
  shadow: "#19192f"
  surface: "#f7f4ec"
  on-surface: "#19192f"
  on-surface-variant: "#4b4550"
  surface-container-lowest: "#ffffff"
  surface-container-low: "#fbf7ee"
  surface-container: "#f2ede1"
  surface-container-high: "#ece5d7"
  surface-container-highest: "#e5ded0"
  outline: "#7b7486"
  outline-variant: "#cbc3b7"
typography:
  display:
    fontFamily: "Space Grotesk, sans-serif"
    fontSize: "4rem"
    fontWeight: 700
    lineHeight: 1.05
    letterSpacing: "-0.02em"
  headline-lg:
    fontFamily: "Space Grotesk, sans-serif"
    fontSize: "2.5rem"
    fontWeight: 700
    lineHeight: 1.15
    letterSpacing: "-0.01em"
  headline-md:
    fontFamily: "Space Grotesk, sans-serif"
    fontSize: "1.75rem"
    fontWeight: 600
    lineHeight: 1.2
  body:
    fontFamily: "Inter, system-ui, sans-serif"
    fontSize: "1rem"
    fontWeight: 400
    lineHeight: 1.5
  price:
    fontFamily: "JetBrains Mono, ui-monospace, monospace"
    fontSize: "1.5rem"
    fontWeight: 700
    lineHeight: 1.33
rounded:
  sm: "0.25rem"
  md: "0.375rem"
  lg: "0.5rem"
  xl: "0.5rem"
components:
  button-primary:
    backgroundColor: "{colors.primary}"
    textColor: "{colors.on-primary}"
    rounded: "{rounded.md}"
    padding: "11px 20px"
  button-primary-hover:
    backgroundColor: "{colors.primary-container}"
  button-outline:
    backgroundColor: "{colors.surface-container-lowest}"
    textColor: "{colors.ink}"
    rounded: "{rounded.md}"
    padding: "11px 20px"
  button-text:
    backgroundColor: "transparent"
    textColor: "{colors.primary-on-surface}"
    rounded: "{rounded.md}"
    padding: "11px 20px"
---

# Design System: PekanGame Storefront

## Overview

**Creative North Star: "The Ink-Stamped Arcade Ledger"**

PekanGame's storefront reads like a pop-art receipt book crossed with an arcade cabinet: warm paper-cream surfaces, hard 2px ink-navy borders, and offset drop-shadows that never blur or glow. Every card looks physically stamped onto the page, not floated above it. The system is deliberately loud in structure (thick borders, blocky corners, bold uppercase display type) but restrained in palette — one electric primary hue carries almost every call-to-action, with a cyan secondary and a magenta tertiary appearing only as small, specific accents (a step indicator, a discount badge), never as competing focal points.

The storefront is **whitelabeled**: a brand picks one theme (see Colors → Themes), light or dark, that swaps every colour role — including the stroke and shadow colour — while the neo-brutalist structural language — hard borders, offset shadows, squared-leaning radius, Space Grotesk display type — stays fixed across every theme. A theme changes the world's *color*, never its *bones*.

Confirmed visual rejections: no gradients, no blur/glassmorphism, no soft ambient shadows, no rounded-pill everything, no purple-and-black "generic AI dark mode" default (see Colors → Dark Mode Rules).

**Key Characteristics:**
- Warm paper-cream base (light) with heavy 2px ink-navy structural borders
- Hard, non-blurred offset shadows (`4px 4px 0`) — elevation by displacement, not blur
- One dominant accent hue per brand; secondary/tertiary appear only as small, deliberate accents
- Space Grotesk display type for headings/CTAs, Inter for body, JetBrains Mono for prices/IDs
- Squared-leaning radius (6-8px) — never pill-shaped

## Colors

The palette is built on a Material-3-style role system (primary/secondary/tertiary/surface, each with an `on-*` legible-text pairing and a `container`/`fixed` tint variant) reused identically by every theme — only the hex values change per theme. What each role colours is listed beside it in `THEME_ROLES` (`storefront/src/lib/theme-presets.ts`).

### Primary
- **Electric Violet** (`#6b38d4`): every primary CTA (Track Order, Top Up Now, Join Membership), the header logo chip, focus caret. Carries roughly the same visual weight on every screen — this is the one hue a visitor should remember.

### Secondary
- **Deep Teal** (`#00687a`) / **Bright Cyan** (`#57dffe` container): small structural accents only — the step-indicator circle, `::selection` highlight, focus ring. Never a full-surface fill.

### Tertiary
- **Hot Magenta** (`#b10e6b`): reserved for a single kind of moment — draws attention to a number the visitor should notice (the "MEMBER -13%" discount badge, review-star fill, hero "bestseller" flame icon). Not a general-purpose third color.

### Neutral
- **Ink Navy** (`#19192f`): every structural 2px border, body text, and (inverted) the dark-mode surface base. Deliberately not pure black (`#000`) — the navy undertone is the system's signature, not an accident.
- **Warm Paper** (`#f7f4ec`): the base page surface. Never stark white — white (`#ffffff`) is reserved for the lowest card container tier only.
- **Muted Plum-Grey** (`#4b4550`, on-surface-variant): secondary/caption text — labels, helper copy, dimmed prices.

### Named Rules
**The One Dominant Rule.** Primary carries every call-to-action on a screen. Secondary and tertiary are structural accents (a badge, an icon, an indicator) — if a redesign reaches for secondary/tertiary to fill a large surface, stop and ask whether that surface should be primary instead.

**The No-Pure-Black Rule.** Ink is `#19192f`, not `#000000`, in both light and dark mode. A pure neutral black paired with a saturated accent is the single most recognizable "AI default palette" tell (antislop Part 1) — the navy undertone is what keeps this system from reading as generic.

### Themes

ADR-150. One flat list in `storefront/src/lib/theme-presets.ts` (canonical; the portal's copy, the storefront's `@theme` role names and the backend's id list are generated from it by `scripts/sync-shared-files.mjs`). Each theme is **complete** — every role in `THEME_ROLES`, a literal hex — and is light or dark on its own; a brand picks one (`affiliate_branding.theme`). Full values live in the source file — do not restate them in DESIGN.md prose; describe identity and behavior instead.

- **Digital Architect** (`default`) — PekanGame's own brand, documented above. Owned brands only (ADR-113).
- **Cyber Bumblebee** — "Ohaha Style", bold golden yellow (`#FFC700`) + solid ink black, white highlights, pop-art energy. The raw yellow is ~1.6:1 on white, so `primary-on-surface` (deep amber `#8a6500`) carries price/link text; `secondary-container`/`secondary-fixed-dim` are solid ink black with `on-secondary-fixed-dim` in yellow, so icon badges read yellow-on-black.
- **Red Giants Edition** — "Selangor Glory", crimson red (`#E51B24`) + golden yellow secondary, ink borders.
- **Cyber Emerald** — "Soloz Classic", gamer green (`#00875a`) + neon coral secondary, clean dark outlines.
- **Hyper Cobalt** — "Esports Cyber", electric blue (`#0052cc`) + arcade orange secondary, crisp typography.
- **Black Gold** (dark) — built from PajoStore's logo: warm charcoal, metallic gold buttons, light-gold prices, warm white text, silver strokes.
- **Midnight Cobalt** (dark) — deep navy layers, electric-blue buttons, arcade-orange accents.
- **Crimson Night** (dark) — red-black layers, crimson buttons, golden accents.

**The Complete-Theme Rule.** A theme sets every role; nothing falls back to Digital Architect. A missing role fails `tsc`, a non-hex value or a stray role fails `theme-presets.test.ts`.

**The Readable-Pair Rule.** Every theme passes `theme-contrast.test.ts`: 4.5:1 for each text pair a component really uses (text on page, card, button, chip, nav, badge), 3:1 for the stroke. A feature that puts a new colour on another adds its pair there. Decorative icons beside text (rating stars, the hero's fire) are not text.

**The Token-Not-Component Rule.** A theme is *only* a token swap — never a component-level `if (theme === 'bumblebee')` branch in JSX and never a `dark:` class. Every component reads through the semantic classes (`text-primary-on-surface`, `bg-secondary-fixed-dim`, …), never a raw hex; `color-tokens.test.ts` fails on a colour class whose role doesn't exist. The one raw colour kept is the white plate behind payment logos; Tailwind palette colours (`emerald-600`) fail the test.

### Dark Mode Rules

A dark theme is a theme of its own (ADR-150), fixed for every visitor — not a viewer toggle, not `prefers-color-scheme`, and not tied to a light theme. The rules below apply to every dark theme; they exist because Digital Architect's first dark build (2026-09-11) read as generic rather than as a brand gone dark.

**The Tinted-Surface Rule.** Dark `--color-surface` and its `-container-*` ramp must carry the theme's own hue family (a purple-black for Digital Architect), never a neutral `#0a0a0a`-style near-black. A neutral dark base plus one saturated accent is the "purple-and-black AI default palette" antislop names explicitly — the exact failure mode to avoid. **Black Gold** is the gold-tinted case: its charcoal (`#0f0e0c` page, `#1a1814` card) leans warm, and gold is kept for action, the active nav and prices (the guard Cyber Bumblebee Dark used before it, ADR-113 2026-11-10 addendum).

**The Every-Surface-Retints Rule.** Every component that reads a semantic surface/secondary/tertiary token retints automatically in dark mode — no component may keep an un-retinted neutral fallback. (Digital Architect's first dark build had exactly this bug: the "Official Partners" strip rendered as a flat mid-grey slab because it fell back to an untouched default instead of a dark-mode token — audited and named 2026-09-24.)

**The Light-Ink Rule.** `--color-ink` (the 2px structural border color) flips to a light stroke in dark mode — a dark-navy border is invisible against a near-black surface, and the hard border is load-bearing to the whole visual language. Because a light ink makes a light bottom-nav pill and a backdrop that lightens the page, the bottom nav and the More drawer read their own roles, `nav` / `on-nav` / `on-nav-muted` / `scrim` (ADR-113 2026-11-10 addendum): a dark theme sets a dark pill and a dark scrim (`dark-scrim.test.ts`). The hard shadow has its own role, `shadow`, so a dark theme picks a shadow that shows instead of a navy block.

**The No-Diluted-Container Rule.** When a theme's `secondary`/`tertiary` base hue is itself near-black or near-white (as Cyber Bumblebee's ink-black secondary is), its M3 "container"/"fixed-dim" tint must not collapse to a neutral grey — pick a value that still reads as a member of the theme's declared palette, verified against WCAG contrast before shipping, in every theme. (Found live 2026-09-24: Bumblebee's `secondary-fixed-dim` was `#8E8EA8`, a washed lavender-grey with no relation to "bold yellow + ink black.")

**The Glow-Needs-a-Reason Rule.** A soft glow under a button or card is allowed only with a stated purpose (elevation, focus) written down — never shipped as a default "because dark mode looks techy." (antislop R-13, Purpose-Gate.)

## Typography

**Display Font:** Space Grotesk (with sans-serif fallback)
**Body Font:** Inter (with system-ui, sans-serif fallback)
**Label/Mono Font:** JetBrains Mono (with ui-monospace, monospace fallback) — prices, order IDs, player IDs; anything the visitor might compare digit-by-digit

**Character:** Space Grotesk's blocky geometric letterforms carry the pop-art/arcade energy in headlines and CTAs; Inter stays fully neutral for body copy so the display type is the only place personality shows. JetBrains Mono's tabular figures keep price columns aligned.

### Hierarchy
- **Display** (700, 4rem, 1.05 line-height, -0.02em tracking): hero headline only.
- **Headline LG** (700, 2.5rem, 1.15 line-height, -0.01em tracking): section titles ("Popular Picks", "Why Choose PekanGame?").
- **Headline MD** (600, 1.75rem, 1.2 line-height): card/modal titles.
- **Headline SM** (600, 1.25rem, 1.4 line-height): subsection headers.
- **Price** (700, 1.5rem, 1.33 line-height, mono, tabular-nums): every RM amount.
- **Body** (400, 1rem, 1.5 line-height): descriptions, FAQ answers.

### Named Rules
**The One Voice Rule.** Only `h1`/`h2`/`h3`/`.font-display` switch to Space Grotesk. Everything else — including UI labels and buttons, which are uppercase via `tracking-wide` rather than a font swap — stays Inter. Two typefaces total, never three.

## Layout

Content max-width `1200px`, centered, `px-4` side gutter down to phone width. Cards and sections stack with no horizontal scroll below 400px (antislop R-03 responsiveness floor). Grids collapse from up to 4 columns (Popular Picks, Why Choose Us) to 2 columns at the `lg` breakpoint down, matching Tailwind's default breakpoint scale — no custom breakpoints defined.

## Elevation & Depth

Hybrid: flat surfaces at rest, depth conveyed entirely through **hard offset shadows** — never blur, never opacity gradients. This is the system's signature and the clearest tell that separates it from generic AI-slop "soft floating card" defaults.

### Shadow Vocabulary
- **`neo`** (`box-shadow: 4px 4px 0 0` the `shadow` role at 90%): display tier — product cards, hero, marketing surfaces.
- **`neo-sm`** (`2px 2px 0 0`, `shadow` at 90%): utility tier — form fields, summary rows, icon badges.
- **`neo-lg`** (`8px 8px 0 0`, `shadow` at 90%): sticky order summary, modals.
- **`neo-hover`** (`box-shadow: 6px 6px 0 0 var(--color-primary)`, `translate(-2px,-2px)`): hover lift, primary-colored shadow, gated on `(hover: hover)` so it never sticks after a mobile tap.
- **`neo-hover-cyan`**: same lift, secondary-container-colored shadow — the primary CTA button's hover state specifically.

### Named Rules
**The Flat-By-Default Rule.** Surfaces are flat at rest. Depth appears only as a hard offset shadow, and shifts (never grows blurrier) on hover/active.

## Shapes

Squared-leaning radius throughout: `0.25rem`/`0.375rem`/`0.5rem` (sm/md/lg — xl is the same as lg, no larger step exists). Buttons and inputs use `md` (6px); cards and containers use `lg` (8px). Never a pill (`rounded-full`) except true circular elements (avatar-style icon chips, the step-indicator dot). Every structural container carries a 2px solid ink border — the border is not optional decoration, it is how a block reads as "a block" in this system.

## Components

### Buttons
- **Shape:** `rounded-md` (6px), 2px ink border, min-height 44px (touch target floor).
- **Primary:** `bg-primary text-on-primary`, `neo` shadow, `neo-hover-cyan` on hover (shadow recolors to secondary-container + lifts). Exactly one filled primary button per screen (ADR-063/064).
- **Outline:** `bg-surface-container-lowest text-ink`, `neo` shadow, plain `neo-hover` (shadow recolors to primary) — secondary actions.
- **Text:** transparent background, `text-primary-on-surface` (not raw `text-primary` — see the Token-Not-Component Rule), fills to `bg-primary-fixed` on hover. Tertiary actions only.
- **Destructive:** `bg-danger text-on-danger`, `neo` shadow, brightness dip on hover.
- All variants: uppercase label, `0.05em` tracking, Space Grotesk (via the shared button base class).

### Badges / Chips
- **Discount badge** ("MEMBER -13%"): `bg-tertiary text-on-tertiary`, pill-free rounded-full corner (the one deliberate pill exception), positioned as a corner overlay on package cards.
- **Status badge** ("Active", "Instant Delivery"): `bg-primary-fixed text-on-primary-fixed` or `bg-warning`, small rounded-md pill, 1px border.

### Cards / Containers
- **Corner Style:** `rounded-lg` (8px).
- **Background:** `bg-surface-container-lowest` (white) on a `bg-surface` (warm paper) page; a themed accent card (Membership promo) uses `bg-secondary-container`/`bg-primary-container` instead.
- **Shadow Strategy:** `neo` at rest; see Elevation & Depth.
- **Border:** 2px solid `border-ink`, always.
- **Internal Padding:** `p-3.5` to `p-5` depending on density.

### Inputs / Fields
- **Style:** 2px `border-ink`, `rounded-md`, `bg-surface-container-lowest`.
- **Focus:** `outline-visible` 2px solid `secondary-container`, 2px offset — never `outline: none` without a replacement (antislop R-32).
- **Caret:** colored `var(--color-primary)` (a small branded detail, not a generic browser default).

### Navigation
- Header: `border-b-2 border-ink` on `bg-surface`, primary-colored logo chip, active link underlined in `border-primary`. Mobile: same structure, no separate treatment beyond responsive stacking.

## Do's and Don'ts

### Do:
- **Do** route every color through the semantic role classes (`text-primary-on-surface`, `bg-secondary-fixed-dim`, `border-ink`, …) — never a raw hex or an inline theme-conditional (the Token-Not-Component Rule).
- **Do** verify a new/changed token's contrast against every surface it can land on (white card, warm-paper page, dark surface) before shipping — `theme-contrast.test.ts` does it for every theme; the Cyber Bumblebee price-text bug (2026-09-24) shipped before that test existed.
- **Do** keep the ink border on every structural container, light or dark — it's the system's signature, not decoration.
- **Do** treat a theme as a pure token swap; component structure and shadow offset/radius/type rules never vary by theme.

### Don't:
- **Don't** use a raw M3 "container"/"fixed-dim" tint without checking what it renders as when the base hue is near-black or near-white — the automatic light/dark-mix math that works for a saturated hue (cyan, coral) collapses to a washed grey for a near-neutral one (the Bumblebee bug).
- **Don't** let dark mode collapse into "neutral near-black + one saturated accent + soft glow" — that is antislop's named "purple-and-black AI default palette," and it is exactly what got Digital Architect's first dark build rejected live.
- **Don't** add a glow, blur, or gradient anywhere in this system without a written reason — the entire elevation model is hard offset shadows, and a soft effect anywhere reads as a foreign design language bolted on.
- **Don't** invent a sixth or seventh accent color on any single screen. Primary dominates; secondary and tertiary are small, deliberate accents — never simultaneous large fills.
