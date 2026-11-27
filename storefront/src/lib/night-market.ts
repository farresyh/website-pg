import { z } from "zod";
import { apiFetch } from "@/lib/api-client";
import { parseResponse } from "@/lib/schema-validation";

/**
 * ADR-141 decisions 25 and 28 (item 187 PR 4a): the Night Market cards.
 * Client-side fetches with the verified-email token (the membership OTP
 * session), never through Next's data cache, which could serve one
 * person's cards to another. The backend answers one of three states.
 */

const CardWireSchema = z.object({
  id: z.number(),
  game: z.object({ id: z.number(), name: z.string(), slug: z.string(), image_url: z.string().nullable() }),
  package: z.object({ id: z.number(), name: z.string() }),
  is_upsize: z.boolean(),
  kind: z.enum(["upsize", "try", "usual", "popular"]),
  status: z.enum(["available", "reserved", "bought"]),
  buyable: z.boolean(),
  normal_price_sen: z.number(),
  price_sen: z.number().nullable(),
  saving_sen: z.number().nullable(),
  revealed: z.boolean(),
});

const GameWireSchema = z.object({ id: z.number(), name: z.string(), slug: z.string(), image_url: z.string().nullable() });

const StateWireSchema = z.discriminatedUnion("state", [
  z.object({ state: z.literal("closed"), opens_at: z.string() }),
  z.object({ state: z.literal("pick_game"), week: z.string(), closes_at: z.string(), games: z.array(GameWireSchema) }),
  z.object({ state: z.literal("cards"), week: z.string(), closes_at: z.string(), reroll_available: z.boolean(), cards: z.array(CardWireSchema) }),
]);

export type NightMarketCard = z.infer<typeof CardWireSchema>;
export type NightMarketGame = z.infer<typeof GameWireSchema>;
export type NightMarketState = z.infer<typeof StateWireSchema>;

const PATH = "/api/night-market/cards";

export async function getNightMarketCards(token: string | null): Promise<NightMarketState> {
  const raw = await apiFetch<unknown>(PATH, { token: token ?? undefined, cache: "no-store" });
  return parseResponse(StateWireSchema, raw, "NightMarketState", PATH);
}

export async function dealNightMarketCards(token: string, gameId: number): Promise<NightMarketState> {
  const raw = await apiFetch<unknown>(PATH, { method: "POST", body: { game_id: gameId }, token });
  return parseResponse(StateWireSchema, raw, "NightMarketState", PATH);
}

export async function swapNightMarketCards(token: string): Promise<NightMarketState> {
  const raw = await apiFetch<unknown>(`${PATH}/reroll`, { method: "POST", token });
  return parseResponse(StateWireSchema, raw, "NightMarketState", `${PATH}/reroll`);
}

const AlertsWireSchema = z.object({ email: z.boolean() });

/** Decision 26: whether this verified email gets the Friday "it's open" email. */
export async function getNightMarketEmailAlert(token: string): Promise<boolean> {
  const raw = await apiFetch<unknown>("/api/night-market/alerts", { token, cache: "no-store" });
  return parseResponse(AlertsWireSchema, raw, "NightMarketAlerts", "/api/night-market/alerts").email;
}

export async function setNightMarketEmailAlert(token: string, email: boolean): Promise<boolean> {
  const raw = await apiFetch<unknown>("/api/night-market/alerts", { method: "PUT", body: { email }, token });
  return parseResponse(AlertsWireSchema, raw, "NightMarketAlerts", "/api/night-market/alerts").email;
}
