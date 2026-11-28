// ADR-150: the storefront's themes. Each theme is complete (every role in
// THEME_ROLES, a literal hex colour) and stands alone, light or dark; a brand
// picks one (`affiliate_branding.theme`). Values live only here:
// `scripts/sync-shared-files.mjs` generates the storefront's `@theme` role
// names (from `default`), the backend's id list and the portal's copy of this
// file, and CI's `theme-preset-drift` job fails on a stale one.
// `theme-contrast.test.ts` checks every theme; add a pair there when a
// feature puts a new colour on another.
// Edit only storefront/src/lib/theme-presets.ts, then run
// `node scripts/sync-shared-files.mjs`.

/** The colour roles (Material 3 names plus our own), each a `--color-*` variable. */
export const THEME_ROLES = [
  "primary", // main action fill (buttons, the centre nav button)
  "on-primary", // text/icons on primary
  "primary-container", // pressed/active primary fill
  "on-primary-container", // text on primary-container
  "primary-fixed", // soft highlight fill (Membership chips, selected rows)
  "on-primary-fixed", // text on primary-fixed
  "primary-on-surface", // the brand colour as readable text on a page or card (prices, links)
  "secondary", // second accent fill
  "on-secondary", // text on secondary
  "secondary-container", // soft accent fill; also the focus outline and text selection
  "on-secondary-container", // text on secondary-container
  "secondary-fixed-dim", // accent block
  "on-secondary-fixed-dim", // icon/text on secondary-fixed-dim
  "tertiary", // third accent: "New" badges, rating stars, decorative icons
  "on-tertiary", // text on tertiary
  "warning", // warning fill; the Night Market hero accent on nav
  "on-warning", // text on warning
  "warning-text", // warning as text on a page
  "success", // success fill and icons
  "on-success", // text on success
  "danger", // error fill
  "on-danger", // text on danger
  "danger-container", // soft error fill
  "on-danger-container", // text on danger-container
  "surface", // page background
  "on-surface", // main text
  "on-surface-variant", // secondary text
  "surface-container-lowest", // cards
  "surface-container-low", // subtle panels
  "surface-container", // panels, inputs, tiles
  "surface-container-high", // raised panels
  "surface-container-highest", // footer
  "surface-variant", // muted blocks
  "outline", // muted strokes and fine text
  "outline-variant", // hairlines and soft borders
  "ink", // the 2px structural stroke
  "shadow", // the hard offset shadow (neo, neo-sm, neo-lg) and placeholder stripes
  "nav", // mobile bottom-nav pills
  "on-nav", // active nav labels
  "on-nav-muted", // inactive nav labels
  "scrim", // popup and drawer backdrop
] as const;

export type ThemeRole = (typeof THEME_ROLES)[number];

export interface Theme {
  id: string;
  name: string;
  tagline: string;
  description: string;
  mode: "light" | "dark";
  /** Only an owned brand may pick it (Digital Architect is PekanGame's own identity, ADR-113). */
  ownedOnly: boolean;
  colors: Record<ThemeRole, string>;
}

export const DEFAULT_THEME_ID = "default";

/** Decision 10 (expand, then contract): the theme an old dark pair maps to. Removed with the old fields. */
export const LEGACY_DARK_THEME_ID = "black-gold";

export const THEMES: Record<string, Theme> = {
  "default": {
    id: "default",
    name: "Digital Architect",
    tagline: "PekanGame Original Neo-Brutalism",
    description: "Electric purple paired with cyan, magenta accents, and ink-navy strokes.",
    mode: "light",
    ownedOnly: true,
    colors: {
      "primary": "#6b38d4",
      "on-primary": "#ffffff",
      "primary-container": "#8455ef",
      "on-primary-container": "#fffbff",
      "primary-fixed": "#e9ddff",
      "on-primary-fixed": "#23005c",
      "primary-on-surface": "#6b38d4",
      "secondary": "#00687a",
      "on-secondary": "#ffffff",
      "secondary-container": "#57dffe",
      "on-secondary-container": "#00363f",
      "secondary-fixed-dim": "#4cd7f6",
      "on-secondary-fixed-dim": "#19192f",
      "tertiary": "#b10e6b",
      "on-tertiary": "#ffffff",
      "warning": "#ffd700",
      "on-warning": "#19192f",
      "warning-text": "#7a5200",
      "success": "#2e7d32",
      "on-success": "#ffffff",
      "danger": "#ba1a1a",
      "on-danger": "#ffffff",
      "danger-container": "#ffdad6",
      "on-danger-container": "#410002",
      "surface": "#f7f4ec",
      "on-surface": "#19192f",
      "on-surface-variant": "#4b4550",
      "surface-container-lowest": "#ffffff",
      "surface-container-low": "#fbf7ee",
      "surface-container": "#f2ede1",
      "surface-container-high": "#ece5d7",
      "surface-container-highest": "#e5ded0",
      "surface-variant": "#e7e2d6",
      "outline": "#7b7486",
      "outline-variant": "#cbc3b7",
      "ink": "#19192f",
      "shadow": "#19192f",
      "nav": "#19192f",
      "on-nav": "#f7f4ec",
      "on-nav-muted": "#f7f4ec99",
      "scrim": "#19192f",
    },
  },
  "bumblebee": {
    id: "bumblebee",
    name: "Cyber Bumblebee",
    tagline: "Ohaha Style — Bold Yellow & Ink Black",
    description: "Pop-art golden yellow with heavy solid black structural strokes and white highlights.",
    mode: "light",
    ownedOnly: false,
    colors: {
      "primary": "#ffc700",
      "on-primary": "#19192f",
      "primary-container": "#e0af00",
      "on-primary-container": "#19192f",
      "primary-fixed": "#fff1b8",
      "on-primary-fixed": "#332500",
      "primary-on-surface": "#8a6500",
      "secondary": "#19192f",
      "on-secondary": "#ffffff",
      "secondary-container": "#19192f",
      "on-secondary-container": "#ffffff",
      "secondary-fixed-dim": "#19192f",
      "on-secondary-fixed-dim": "#ffc700",
      "tertiary": "#ff9500",
      "on-tertiary": "#19192f",
      "warning": "#ffc700",
      "on-warning": "#19192f",
      "warning-text": "#7a5200",
      "success": "#2e7d32",
      "on-success": "#ffffff",
      "danger": "#ba1a1a",
      "on-danger": "#ffffff",
      "danger-container": "#ffdad6",
      "on-danger-container": "#410002",
      "surface": "#fff8e1",
      "on-surface": "#19192f",
      "on-surface-variant": "#4b4630",
      "surface-container-lowest": "#ffffff",
      "surface-container-low": "#fff3d6",
      "surface-container": "#ffecb8",
      "surface-container-high": "#ffe49a",
      "surface-container-highest": "#ffdb7a",
      "surface-variant": "#ffe9ad",
      "outline": "#7b7050",
      "outline-variant": "#e0c98a",
      "ink": "#19192f",
      "shadow": "#19192f",
      "nav": "#19192f",
      "on-nav": "#fff8e1",
      "on-nav-muted": "#fff8e199",
      "scrim": "#19192f",
    },
  },
  "redgiants": {
    id: "redgiants",
    name: "Red Giants Edition",
    tagline: "Selangor Glory — Crimson Red & Golden Yellow",
    description: "Champion esports crimson red with vibrant golden yellow contrast and ink borders.",
    mode: "light",
    ownedOnly: false,
    colors: {
      "primary": "#e51b24",
      "on-primary": "#ffffff",
      "primary-container": "#ba1119",
      "on-primary-container": "#ffffff",
      "primary-fixed": "#ffd6d8",
      "on-primary-fixed": "#4d0005",
      "primary-on-surface": "#e01a22",
      "secondary": "#ffd200",
      "on-secondary": "#19192f",
      "secondary-container": "#ffe666",
      "on-secondary-container": "#423400",
      "secondary-fixed-dim": "#ffde4d",
      "on-secondary-fixed-dim": "#19192f",
      "tertiary": "#ffa000",
      "on-tertiary": "#19192f",
      "warning": "#ffd200",
      "on-warning": "#19192f",
      "warning-text": "#7a5200",
      "success": "#2e7d32",
      "on-success": "#ffffff",
      "danger": "#ba1a1a",
      "on-danger": "#ffffff",
      "danger-container": "#ffdad6",
      "on-danger-container": "#410002",
      "surface": "#fff5f5",
      "on-surface": "#19192f",
      "on-surface-variant": "#5a4040",
      "surface-container-lowest": "#ffffff",
      "surface-container-low": "#ffecec",
      "surface-container": "#ffdede",
      "surface-container-high": "#ffcfcf",
      "surface-container-highest": "#ffbdbd",
      "surface-variant": "#ffd9d9",
      "outline": "#8a6060",
      "outline-variant": "#e0b8b8",
      "ink": "#19192f",
      "shadow": "#19192f",
      "nav": "#19192f",
      "on-nav": "#fff5f5",
      "on-nav-muted": "#fff5f599",
      "scrim": "#19192f",
    },
  },
  "emerald": {
    id: "emerald",
    name: "Cyber Emerald",
    tagline: "Soloz Classic — Gamer Green & Neon Coral",
    description: "High-contrast arcade gamer green with neon coral punch and clean dark outlines.",
    mode: "light",
    ownedOnly: false,
    colors: {
      "primary": "#00875a",
      "on-primary": "#ffffff",
      "primary-container": "#006644",
      "on-primary-container": "#ffffff",
      "primary-fixed": "#b8f5d8",
      "on-primary-fixed": "#003822",
      "primary-on-surface": "#008357",
      "secondary": "#ff5630",
      "on-secondary": "#19192f",
      "secondary-container": "#ff8f73",
      "on-secondary-container": "#4d1000",
      "secondary-fixed-dim": "#ffa38b",
      "on-secondary-fixed-dim": "#19192f",
      "tertiary": "#36b37e",
      "on-tertiary": "#19192f",
      "warning": "#ffd23f",
      "on-warning": "#19192f",
      "warning-text": "#7a5200",
      "success": "#2e7d32",
      "on-success": "#ffffff",
      "danger": "#ba1a1a",
      "on-danger": "#ffffff",
      "danger-container": "#ffdad6",
      "on-danger-container": "#410002",
      "surface": "#f2fbf6",
      "on-surface": "#19192f",
      "on-surface-variant": "#3d5548",
      "surface-container-lowest": "#ffffff",
      "surface-container-low": "#e6f7ee",
      "surface-container": "#d3f0e0",
      "surface-container-high": "#bfe8d1",
      "surface-container-highest": "#a9dfc1",
      "surface-variant": "#cdeedb",
      "outline": "#5f8070",
      "outline-variant": "#b7d9c5",
      "ink": "#19192f",
      "shadow": "#19192f",
      "nav": "#19192f",
      "on-nav": "#f2fbf6",
      "on-nav-muted": "#f2fbf699",
      "scrim": "#19192f",
    },
  },
  "cobalt": {
    id: "cobalt",
    name: "Hyper Cobalt",
    tagline: "Esports Cyber — Electric Blue & Arcade Orange",
    description: "High-voltage electric blue with saturated arcade orange accents and crisp typography.",
    mode: "light",
    ownedOnly: false,
    colors: {
      "primary": "#0052cc",
      "on-primary": "#ffffff",
      "primary-container": "#0747a6",
      "on-primary-container": "#ffffff",
      "primary-fixed": "#d0e2ff",
      "on-primary-fixed": "#001d66",
      "primary-on-surface": "#0052cc",
      "secondary": "#ff7a00",
      "on-secondary": "#19192f",
      "secondary-container": "#ffa347",
      "on-secondary-container": "#522200",
      "secondary-fixed-dim": "#ffb870",
      "on-secondary-fixed-dim": "#19192f",
      "tertiary": "#00b8d9",
      "on-tertiary": "#19192f",
      "warning": "#ffc700",
      "on-warning": "#19192f",
      "warning-text": "#7a5200",
      "success": "#2e7d32",
      "on-success": "#ffffff",
      "danger": "#ba1a1a",
      "on-danger": "#ffffff",
      "danger-container": "#ffdad6",
      "on-danger-container": "#410002",
      "surface": "#f2f7fd",
      "on-surface": "#19192f",
      "on-surface-variant": "#3d4a5c",
      "surface-container-lowest": "#ffffff",
      "surface-container-low": "#e6effb",
      "surface-container": "#d3e3f7",
      "surface-container-high": "#bfd6f2",
      "surface-container-highest": "#a9c8ed",
      "surface-variant": "#cddff5",
      "outline": "#5f7185",
      "outline-variant": "#b7cbe0",
      "ink": "#19192f",
      "shadow": "#19192f",
      "nav": "#19192f",
      "on-nav": "#f2f7fd",
      "on-nav-muted": "#f2f7fd99",
      "scrim": "#19192f",
    },
  },
  "black-gold": {
    id: "black-gold",
    name: "Black Gold",
    tagline: "Charcoal & Metallic Gold",
    description: "Warm charcoal with metallic gold buttons, light-gold prices, warm white text and silver strokes.",
    mode: "dark",
    ownedOnly: false,
    colors: {
      "primary": "#d4a82a",
      "on-primary": "#14120e",
      "primary-container": "#b88e1e",
      "on-primary-container": "#14120e",
      "primary-fixed": "#3a3018",
      "on-primary-fixed": "#f2c94c",
      "primary-on-surface": "#f2c94c",
      "secondary": "#f4eedf",
      "on-secondary": "#14120e",
      "secondary-container": "#2b2721",
      "on-secondary-container": "#f4eedf",
      "secondary-fixed-dim": "#3a3018",
      "on-secondary-fixed-dim": "#f2c94c",
      "tertiary": "#e8b931",
      "on-tertiary": "#14120e",
      "warning": "#f2c94c",
      "on-warning": "#14120e",
      "warning-text": "#f2c94c",
      "success": "#5bd08a",
      "on-success": "#0f0e0c",
      "danger": "#ff6b6b",
      "on-danger": "#14120e",
      "danger-container": "#3d1a18",
      "on-danger-container": "#ffb4ab",
      "surface": "#0f0e0c",
      "on-surface": "#f4eedf",
      "on-surface-variant": "#b9b1a0",
      "surface-container-lowest": "#1a1814",
      "surface-container-low": "#151310",
      "surface-container": "#221f1a",
      "surface-container-high": "#2b2721",
      "surface-container-highest": "#0a0908",
      "surface-variant": "#221f1a",
      "outline": "#a8a39a",
      "outline-variant": "#2e2a24",
      "ink": "#a8a39a",
      "shadow": "#000000",
      "nav": "#1a1814",
      "on-nav": "#f2c94c",
      "on-nav-muted": "#a8a39a",
      "scrim": "#000000",
    },
  },
  "midnight-cobalt": {
    id: "midnight-cobalt",
    name: "Midnight Cobalt",
    tagline: "Esports Night — Deep Navy & Electric Blue",
    description: "Deep navy layers with electric-blue buttons and arcade-orange accents.",
    mode: "dark",
    ownedOnly: false,
    colors: {
      "primary": "#4c8dff",
      "on-primary": "#0b1120",
      "primary-container": "#3a7cf0",
      "on-primary-container": "#0b1120",
      "primary-fixed": "#1b2a4f",
      "on-primary-fixed": "#b9d1ff",
      "primary-on-surface": "#7aa9ff",
      "secondary": "#ff8a2a",
      "on-secondary": "#0b1120",
      "secondary-container": "#3a2412",
      "on-secondary-container": "#ffc59a",
      "secondary-fixed-dim": "#3a2412",
      "on-secondary-fixed-dim": "#ff9d4d",
      "tertiary": "#22d3ee",
      "on-tertiary": "#0b1120",
      "warning": "#ffc43d",
      "on-warning": "#0b1120",
      "warning-text": "#ffc43d",
      "success": "#4ade80",
      "on-success": "#0b1120",
      "danger": "#ff6b6b",
      "on-danger": "#0b1120",
      "danger-container": "#3d1a1d",
      "on-danger-container": "#ffb4b4",
      "surface": "#0b1120",
      "on-surface": "#e6ecf8",
      "on-surface-variant": "#9fb0cc",
      "surface-container-lowest": "#131b2e",
      "surface-container-low": "#0f1726",
      "surface-container": "#1a2440",
      "surface-container-high": "#222e4f",
      "surface-container-highest": "#070b15",
      "surface-variant": "#1a2440",
      "outline": "#8796b3",
      "outline-variant": "#26314d",
      "ink": "#6f84ad",
      "shadow": "#000000",
      "nav": "#131b2e",
      "on-nav": "#7aa9ff",
      "on-nav-muted": "#9fb0cc",
      "scrim": "#000000",
    },
  },
  "crimson-night": {
    id: "crimson-night",
    name: "Crimson Night",
    tagline: "Champion Night — Black Red & Gold",
    description: "Red-black layers with crimson buttons and golden accents.",
    mode: "dark",
    ownedOnly: false,
    colors: {
      "primary": "#ff4d5a",
      "on-primary": "#120a0b",
      "primary-container": "#f0404d",
      "on-primary-container": "#120a0b",
      "primary-fixed": "#3d1519",
      "on-primary-fixed": "#ffb3b9",
      "primary-on-surface": "#ff7a84",
      "secondary": "#ffd23f",
      "on-secondary": "#120a0b",
      "secondary-container": "#3a2e10",
      "on-secondary-container": "#ffe58a",
      "secondary-fixed-dim": "#3a2e10",
      "on-secondary-fixed-dim": "#ffd23f",
      "tertiary": "#ffd23f",
      "on-tertiary": "#120a0b",
      "warning": "#ffd23f",
      "on-warning": "#120a0b",
      "warning-text": "#ffd23f",
      "success": "#5bd08a",
      "on-success": "#120a0b",
      "danger": "#ff8a80",
      "on-danger": "#120a0b",
      "danger-container": "#3d1a18",
      "on-danger-container": "#ffb4ab",
      "surface": "#120a0b",
      "on-surface": "#f6e9ea",
      "on-surface-variant": "#c4a3a7",
      "surface-container-lowest": "#1c1012",
      "surface-container-low": "#170d0f",
      "surface-container": "#26161a",
      "surface-container-high": "#301c21",
      "surface-container-highest": "#0b0607",
      "surface-variant": "#26161a",
      "outline": "#a8898c",
      "outline-variant": "#33201f",
      "ink": "#9c7a7e",
      "shadow": "#000000",
      "nav": "#1c1012",
      "on-nav": "#ffd23f",
      "on-nav-muted": "#c4a3a7",
      "scrim": "#000000",
    },
  },
};

export function getTheme(id?: string | null): Theme {
  return (id && THEMES[id]) || THEMES[DEFAULT_THEME_ID];
}

/** The `:root` block a page carries for its theme. */
export function themeCss(theme: Theme): string {
  return `:root { ${THEME_ROLES.map((role) => `--color-${role}: ${theme.colors[role]};`).join(" ")} }`;
}

/** The themes an Affiliate may pick, in list order. */
export function affiliateThemes(): Theme[] {
  return Object.values(THEMES).filter((theme) => !theme.ownedOnly);
}

/**
 * ADR-150 decision 10 (expand, then contract): the theme for the old
 * `theme_preset` + `theme_mode` pair, while a cached or older payload still
 * carries only that pair. Removed with the old fields.
 */
export function themeFromLegacy(preset?: string | null, mode?: string | null): string {
  // Cyber Bumblebee dark, the only dark pair a brand ever used, became Black Gold (ADR-150 PR 2).
  if (mode === "dark") return LEGACY_DARK_THEME_ID;
  return preset && THEMES[preset] ? preset : DEFAULT_THEME_ID;
}
