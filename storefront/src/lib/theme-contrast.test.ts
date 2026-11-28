import { test } from "node:test";
import assert from "node:assert/strict";
import { THEMES, type ThemeRole } from "./theme-presets.ts";

/**
 * ADR-150 decision 7: every theme is readable. Each pair is a colour a
 * component really puts on another (text on its background, or the stroke
 * on a page or card). A feature that puts a new colour on another adds its
 * pair here. Decorative icons beside text (rating stars, the hero's fire)
 * are not text and are left out.
 */
const TEXT: [ThemeRole, ThemeRole][] = [
  ["on-surface", "surface"],
  ["on-surface", "surface-container-lowest"],
  ["on-surface-variant", "surface"],
  ["on-surface-variant", "surface-container-lowest"],
  ["primary-on-surface", "surface"], // prices and links
  ["primary-on-surface", "surface-container-lowest"], // prices on cards, Night Market cards
  ["on-primary", "primary"],
  ["on-primary-container", "primary-container"],
  ["on-primary-fixed", "primary-fixed"], // Membership chips
  ["on-secondary", "secondary"],
  ["on-secondary-container", "secondary-container"],
  ["on-secondary-fixed-dim", "secondary-fixed-dim"],
  ["on-tertiary", "tertiary"], // "New" and package badges, the Joki button
  ["on-nav", "nav"],
  ["on-nav-muted", "nav"],
  ["warning", "nav"], // the Night Market hero eyebrow
  ["on-warning", "warning"],
  ["warning-text", "surface"],
  ["warning-text", "surface-container-lowest"], // the payment method "Activating" badge
  ["success", "surface"],
  ["success", "surface-container-lowest"],
  ["on-success", "success"],
  ["on-danger", "danger"],
  ["on-danger-container", "danger-container"],
];
const STROKE: [ThemeRole, ThemeRole][] = [
  ["ink", "surface"],
  ["ink", "surface-container-lowest"],
];

function rgba(hex: string): [number, number, number, number] {
  const n = hex.slice(1);
  const alpha = n.length === 8 ? parseInt(n.slice(6, 8), 16) / 255 : 1;
  return [parseInt(n.slice(0, 2), 16), parseInt(n.slice(2, 4), 16), parseInt(n.slice(4, 6), 16), alpha];
}

function luminance([r, g, b]: number[]): number {
  const channel = (c: number) => {
    const s = c / 255;
    return s <= 0.03928 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
  };
  return 0.2126 * channel(r) + 0.7152 * channel(g) + 0.0722 * channel(b);
}

/** WCAG contrast; a translucent foreground is composited on the background first. */
function contrast(fg: string, bg: string): number {
  const [br, bgG, bb] = rgba(bg);
  const [fr, fgG, fb, a] = rgba(fg);
  const mixed = [fr * a + br * (1 - a), fgG * a + bgG * (1 - a), fb * a + bb * (1 - a)];
  const [hi, lo] = [luminance(mixed), luminance([br, bgG, bb])].sort((x, y) => y - x);
  return (hi + 0.05) / (lo + 0.05);
}

test("contrast maths matches WCAG", () => {
  assert.equal(contrast("#000000", "#ffffff").toFixed(1), "21.0");
  assert.equal(contrast("#ffffff", "#ffffff").toFixed(1), "1.0");
});

test("every theme passes 4.5:1 for text and 3:1 for strokes", () => {
  const failures = Object.values(THEMES).flatMap((theme) => [
    ...TEXT.filter(([fg, bg]) => contrast(theme.colors[fg], theme.colors[bg]) < 4.5).map(([fg, bg]) => [theme.id, fg, bg, 4.5] as const),
    ...STROKE.filter(([fg, bg]) => contrast(theme.colors[fg], theme.colors[bg]) < 3).map(([fg, bg]) => [theme.id, fg, bg, 3] as const),
  ]);
  assert.deepEqual(
    failures.map(([id, fg, bg, min]) => `${id}: ${fg} on ${bg} is ${contrast(THEMES[id].colors[fg], THEMES[id].colors[bg]).toFixed(2)}:1, needs ${min}:1`),
    [],
  );
});
