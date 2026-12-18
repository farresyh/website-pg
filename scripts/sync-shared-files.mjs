#!/usr/bin/env node
// Writes the partner portal's generated copies of files another app owns:
//  - the affiliate storefront theme presets (storefront → reseller), which
//    must stay byte-for-byte identical (see the header inside that file,
//    ADR-081/090);
//  - the ADR-104 design tokens and the font files they declare
//    (admin → reseller), ADR-128 decision 7;
//  - the shared component kit: the admin's `components/ui` PrimeReact
//    wrappers and its `lib/utils` `cn` helper (admin → reseller), ADR-128
//    2026-10-26 addendum. `RichTextEditor` (the one hand-rolled primitive)
//    is deliberately NOT shared;
//  - the Reports date presets and ranked bar list (admin → reseller), for
//    the affiliate portal's Reports page, ADR-149 decision 18;
//  - the official payment marks and the CHIP badge (storefront → reseller),
//    so the portal's top-up shows the same artwork as checkout;
//  - the FPX bank list (backend → storefront and reseller), ADR-130: the backend
//    validates against `backend/config/fpx-banks.json`, both frontends render
//    the same file; the 20 bank logos (storefront → reseller) are named by its
//    codes.
//  - the phone helpers (storefront → admin and reseller), ADR-116
//    2026-12-13 addendum: one list of countries and one possibility check
//    for every phone field, whichever design system draws it;
//  - from the storefront themes (ADR-150): the storefront's `@theme` colour
//    roles (the `default` theme's values, so Tailwind generates every class)
//    and the backend's theme list (id, mode, owned-only), which
//    `UpdateBrandingRequest` validates against. Importing the .ts file needs
//    Node 22.18 or later (type stripping on by default).
// A copy lives inside reseller/ so Vercel's per-app ignoreCommand rebuilds
// the portal whenever its copy changes. CI's `theme-preset-drift` job runs
// this and fails on any diff — run it locally after editing a source.
import { mkdirSync, readFileSync, writeFileSync } from "node:fs";
import { fileURLToPath } from "node:url";
import { dirname, join } from "node:path";

const repoRoot = dirname(dirname(fileURLToPath(import.meta.url)));

// The shared kit: the admin's PrimeReact wrappers plus its `cn` helper.
// Verbatim copy (no banner) — they carry `'use client'` as the first line
// and `@/` imports that resolve identically in the portal.
const KIT = [
  "button", "charge-note", "datatable", "dialog", "input", "label", "option-select",
  "download-menu", "phone-input", "popover", "select", "switch", "tabs", "tag", "textarea", "toast",
].map((name) => ({
  source: `admin/src/components/ui/${name}.tsx`,
  target: `reseller/src/components/ui/${name}.tsx`,
  banner: "",
}));

const copies = [
  { source: "storefront/src/lib/theme-presets.ts", target: "reseller/src/lib/theme-presets.ts", banner: "" },
  {
    source: "admin/src/app/tokens.css",
    target: "reseller/src/app/tokens.generated.css",
    banner: "/* GENERATED from admin/src/app/tokens.css by scripts/sync-shared-files.mjs. Do not edit. */\n",
  },
  { source: "admin/src/lib/utils.ts", target: "reseller/src/lib/utils.ts", banner: "" },
  { source: "admin/src/lib/date-range.ts", target: "reseller/src/lib/date-range.ts", banner: "" },
  { source: "admin/src/components/reports/HorizontalBarList.tsx", target: "reseller/src/components/reports/HorizontalBarList.tsx", banner: "" },
  ...KIT,
  ...["jetbrains-mono-400.woff2", "jetbrains-mono-500.woff2"].map((font) => ({
    source: `admin/src/app/fonts/${font}`,
    target: `reseller/src/app/fonts/${font}`,
    banner: null,
  })),
  // ADR-148 F1: PekanClip's fonts are the storefront's (Space Grotesk, Inter, JetBrains Mono).
  ...["space-grotesk-latin.woff2", "inter-latin.woff2", "jetbrains-mono-latin.woff2"].map((font) => ({
    source: `storefront/src/app/fonts/${font}`,
    target: `reseller/src/app/fonts/clip-${font}`,
    banner: null,
  })),
  // The portal's "Powered by CHIP" mark (top-ups stay on CHIP) is its own file
  // since the storefront dropped every CHIP mark (ADR-022 multi-gateway review addendum, decision 14).
  ...["payments/fpx.png", "payments/duitnow-qr.svg", "payments/cards.svg"].map((image) => ({
    source: `storefront/public/images/${image}`,
    target: `reseller/public/images/${image}`,
    banner: null,
  })),
];

const PHONE = "storefront/src/lib/phone.ts";
const PHONE_BANNER = "/* GENERATED from storefront/src/lib/phone.ts by scripts/sync-shared-files.mjs. Do not edit. */\n";
copies.push(
  { source: PHONE, target: "admin/src/lib/phone.ts", banner: PHONE_BANNER },
  { source: PHONE, target: "reseller/src/lib/phone.ts", banner: PHONE_BANNER },
);

const FPX_BANKS = "backend/config/fpx-banks.json";
copies.push(
  { source: FPX_BANKS, target: "storefront/src/lib/fpx-banks.json", banner: "" },
  { source: FPX_BANKS, target: "reseller/src/lib/fpx-banks.json", banner: "" },
  ...JSON.parse(readFileSync(join(repoRoot, FPX_BANKS), "utf8")).map(({ code }) => ({
    source: `storefront/public/images/banks/${code.toLowerCase()}.webp`,
    target: `reseller/public/images/banks/${code.toLowerCase()}.webp`,
    banner: null,
  })),
);

for (const { source, target, banner } of copies) {
  mkdirSync(dirname(join(repoRoot, target)), { recursive: true });
  const content = readFileSync(join(repoRoot, source));
  // A banner goes only on text; binary files (fonts) are copied byte for byte.
  writeFileSync(join(repoRoot, target), banner === null ? content : banner + content.toString("utf8"));
  console.log(`Synced ${target}\n  from ${source}`);
}

// ADR-150: generated from the themes, not copied.
const { THEMES, THEME_ROLES, DEFAULT_THEME_ID } = await import(join(repoRoot, "storefront/src/lib/theme-presets.ts"));
const CLIP_ROLES = {
  primary: "primary", hover: "primary-container", fixed: "primary-fixed", "on-fixed": "on-primary-fixed",
  "on-primary": "on-primary", cyan: "secondary-container", teal: "secondary", "on-cyan": "on-secondary-container",
  magenta: "tertiary", warning: "warning", "warning-text": "warning-text", success: "success", danger: "danger",
  "danger-container": "danger-container", ink: "ink", muted: "on-surface-variant", outline: "outline",
  "outline-variant": "outline-variant", page: "surface", low: "surface-container-low", container: "surface-container",
  high: "surface-container-high", card: "surface-container-lowest",
};
const generated = [
  {
    target: "storefront/src/app/theme-roles.generated.css",
    content:
      "/* GENERATED from storefront/src/lib/theme-presets.ts by scripts/sync-shared-files.mjs. Do not edit. */\n" +
      "@theme {\n" +
      THEME_ROLES.map((role) => `  --color-${role}: ${THEMES[DEFAULT_THEME_ID].colors[role]};\n`).join("") +
      "}\n",
  },
  {
    // ADR-148 F1: PekanClip follows the PekanGame default theme. Names are the clip design's
    // (FigCraft v2 "PekanClip Colors"), prefixed `pc-` so they never meet the portal's own tokens.
    target: "reseller/src/app/clip-theme.generated.css",
    content:
      "/* GENERATED from storefront/src/lib/theme-presets.ts by scripts/sync-shared-files.mjs. Do not edit. */\n" +
      "@theme {\n" +
      Object.entries(CLIP_ROLES).map(([name, role]) => `  --color-pc-${name}: ${THEMES[DEFAULT_THEME_ID].colors[role]};\n`).join("") +
      "}\n",
  },
  {
    target: "backend/config/storefront-themes.json",
    content:
      JSON.stringify(
        Object.values(THEMES).map(({ id, mode, ownedOnly }) => ({ id, mode, owned_only: ownedOnly })),
        null,
        2,
      ) + "\n",
  },
];
for (const { target, content } of generated) {
  writeFileSync(join(repoRoot, target), content);
  console.log(`Generated ${target}`);
}
