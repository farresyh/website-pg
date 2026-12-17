import { test } from "node:test";
import assert from "node:assert/strict";
import { relatedGames } from "./related-games.ts";

const g = (slug: string, category: string) => ({ slug, name: slug, category });
const catalog = [
  g("mobile-legends-malaysia", "MOBA"),
  g("mobile-legends-indonesia", "MOBA"),
  g("mobile-legends-singapore", "MOBA"),
  g("honor-of-kings", "MOBA"),
  g("pokemon-unite", "MOBA"),
  g("free-fire-malaysia", "Battle Royale"),
  g("free-fire-global", "Battle Royale"),
  g("pubg-mobile-global", "Battle Royale"),
  g("valorant-malaysia", "FPS"),
];

const slugs = (games: { slug: string }[]) => games.map((x) => x.slug);

test("the other regions are the game's server variants", () => {
  const { variants } = relatedGames(g("mobile-legends-malaysia", "MOBA"), catalog);
  assert.deepEqual(slugs(variants), ["mobile-legends-indonesia", "mobile-legends-singapore"]);
});

test("more games: same category first, one per family, never the game itself or its variants", () => {
  const { more } = relatedGames(g("mobile-legends-malaysia", "MOBA"), catalog);
  assert.deepEqual(slugs(more), ["honor-of-kings", "pokemon-unite", "free-fire-malaysia", "pubg-mobile-global", "valorant-malaysia"]);
});

test("a game with no variant has none", () => {
  assert.deepEqual(relatedGames(g("valorant-malaysia", "FPS"), catalog).variants, []);
  assert.deepEqual(relatedGames(g("zenless", ""), catalog).variants, []);
});

test("more games is capped at six", () => {
  const many = Array.from({ length: 20 }, (_, i) => g(`game${i}`, "RPG"));
  assert.equal(relatedGames(g("other", "RPG"), many).more.length, 6);
});
