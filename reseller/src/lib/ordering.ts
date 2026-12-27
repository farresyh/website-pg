import { apiFetch } from "@/lib/api-client";

/**
 * ADR-159 decisions 10 to 17: ordering in the portal. The browser sends the
 * product code and the price it showed; the server decides the price, checks
 * the player ID again and refuses to charge more than was shown.
 */

export interface OrderPackage {
  code: string;
  name: string;
  price_sen: number;
  /** When a scheduled supplier cutoff ends (UTC); it can still be ordered. */
  available_at: string | null;
}

export interface OrderGame {
  code: string;
  name: string;
  checkout_input: { field: "server_id" | "zone_id" | null; options: string[] | null; player_id_format: "numeric" | "text" };
  packages: OrderPackage[];
}

export interface RepeatOrder {
  order_number: string;
  created_at: string | null;
}

export interface OrderQuote {
  product_code: string;
  game_name: string;
  package_name: string;
  player_id: string;
  server_id: string | null;
  /** False when the game has no ID check, or the check could not answer. */
  id_checked: boolean;
  nickname: string | null;
  price_sen: number;
  balance_sen: number;
  /** The same package and player in the last 10 minutes, on any channel. */
  repeat_of: RepeatOrder | null;
}

export interface OrderInput {
  product_code: string;
  player_id: string;
  server_id: string | null;
}

export function getOrderingOpen(token: string) {
  return apiFetch<{ open: boolean }>("/api/reseller-portal/ordering", { token });
}

export function getOrderCatalog(token: string) {
  return apiFetch<{ games: OrderGame[] }>("/api/reseller-portal/ordering/catalog", { token });
}

export function quoteOrder(token: string, input: OrderInput) {
  return apiFetch<OrderQuote>("/api/reseller-portal/ordering/quote", { method: "POST", token, body: input });
}

/** Send the same `idempotencyKey` again after a lost answer: it returns the same order and charges nothing more. */
export function placeOrder(token: string, quote: OrderQuote, idempotencyKey: string, acceptRepeat: boolean) {
  return apiFetch<{ order_number: string }>("/api/reseller-portal/orders", {
    method: "POST",
    token,
    body: {
      product_code: quote.product_code,
      player_id: quote.player_id,
      server_id: quote.server_id,
      max_price_sen: quote.price_sen,
      idempotency_key: idempotencyKey,
      accept_repeat: acceptRepeat,
    },
  });
}
